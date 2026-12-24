<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Allocator for `campaigns.campaign_code` — `CMP-<YYYY>-<4-digit>`, per year
 * per tenant (e.g. CMP-2027-0007).
 *
 * Mirrors App\Support\SupportCaseNumbering's driver-aware MAX+1. Unlike that
 * allocator this one is expected to be called from inside the creating
 * transaction, and the `unique(tenant_id, campaign_code)` index is the real
 * guard — two concurrent creates race to the same number and the loser gets a
 * constraint violation rather than a duplicate. Campaign creation is rare
 * (a handful per year, one operator at a time), so a retry loop would be
 * dead weight; the unique index is the correctness boundary.
 */
final class CampaignNumbering
{
    public static function next(int $tenantId, ?Carbon $now = null): string
    {
        // Thai business year — a campaign created at 06:00 ICT on 1 Jan must
        // not be numbered into the previous year (app timezone is UTC).
        $now = $now ?? Carbon::now('Asia/Bangkok');
        $prefix = 'CMP-'.$now->format('Y').'-';
        $suffixStart = strlen($prefix) + 1;

        // SUBSTRING/REGEXP/CAST-AS-UNSIGNED are MySQL-only; sqlite (the test
        // connection) needs SUBSTR/GLOB/CAST-AS-INTEGER. Same result on both.
        if (DB::connection()->getDriverName() === 'sqlite') {
            $numericGuard = "SUBSTR(campaign_code, {$suffixStart}) GLOB '[0-9]*' AND SUBSTR(campaign_code, {$suffixStart}) NOT GLOB '*[^0-9]*'";
            $maxExpr = "CAST(SUBSTR(campaign_code, {$suffixStart}) AS INTEGER)";
        } else {
            $numericGuard = "SUBSTRING(campaign_code, {$suffixStart}) REGEXP '^[0-9]+$'";
            $maxExpr = "CAST(SUBSTRING(campaign_code, {$suffixStart}) AS UNSIGNED)";
        }

        $maxNum = (int) DB::table('campaigns')
            ->where('tenant_id', $tenantId)
            ->where('campaign_code', 'like', $prefix.'%')
            ->whereRaw($numericGuard)
            ->max(DB::raw($maxExpr));

        return $prefix.str_pad((string) ($maxNum + 1), 4, '0', STR_PAD_LEFT);
    }
}
