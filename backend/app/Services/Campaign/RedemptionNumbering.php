<?php

declare(strict_types=1);

namespace App\Services\Campaign;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Allocator for `campaign_redemptions.request_no` — `RWD-<YYYY>-<5-digit>`,
 * per year per tenant.
 *
 * Mirrors App\Support\CampaignNumbering. Always called from inside the
 * redeem transaction while the campaign row is locked, so the MAX+1 cannot
 * race for a given campaign; the unique(tenant_id, request_no) index covers
 * the cross-campaign case.
 */
final class RedemptionNumbering
{
    public static function next(int $tenantId, ?Carbon $now = null): string
    {
        $now = $now ?? Carbon::now('Asia/Bangkok');
        $prefix = 'RWD-'.$now->format('Y').'-';
        $suffixStart = strlen($prefix) + 1;

        if (DB::connection()->getDriverName() === 'sqlite') {
            $guard = "SUBSTR(request_no, {$suffixStart}) GLOB '[0-9]*' AND SUBSTR(request_no, {$suffixStart}) NOT GLOB '*[^0-9]*'";
            $maxExpr = "CAST(SUBSTR(request_no, {$suffixStart}) AS INTEGER)";
        } else {
            $guard = "SUBSTRING(request_no, {$suffixStart}) REGEXP '^[0-9]+$'";
            $maxExpr = "CAST(SUBSTRING(request_no, {$suffixStart}) AS UNSIGNED)";
        }

        $max = (int) DB::table('campaign_redemptions')
            ->where('tenant_id', $tenantId)
            ->where('request_no', 'like', $prefix.'%')
            ->whereRaw($guard)
            ->max(DB::raw($maxExpr));

        return $prefix.str_pad((string) ($max + 1), 5, '0', STR_PAD_LEFT);
    }
}
