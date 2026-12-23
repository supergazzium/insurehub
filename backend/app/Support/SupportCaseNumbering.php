<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Allocator for `support_cases.case_no` — `CASE-<YYYY>-<4-digit>`, per year
 * per tenant (e.g. CASE-2026-0412, matching the format the old mock data used
 * so existing screenshots and staff habits still read correctly).
 *
 * The driver-aware MAX+1 logic mirrors App\Support\PolicyNumbering, which is
 * bound to the `policies` table and so can't be reused directly. Kept separate
 * rather than generalised because the two allocators have different formats
 * and reset periods, and merging them would make both harder to read.
 */
final class SupportCaseNumbering
{
    public static function next(int $tenantId, ?Carbon $now = null): string
    {
        $now = $now ?? Carbon::now();
        $prefix = 'CASE-'.$now->format('Y').'-';
        $suffixStart = strlen($prefix) + 1;

        // SUBSTRING/REGEXP/CAST-AS-UNSIGNED are MySQL-only; sqlite (the test
        // connection) needs SUBSTR/GLOB/CAST-AS-INTEGER. Same result on both.
        if (DB::connection()->getDriverName() === 'sqlite') {
            $numericGuard = "SUBSTR(case_no, {$suffixStart}) GLOB '[0-9]*' AND SUBSTR(case_no, {$suffixStart}) NOT GLOB '*[^0-9]*'";
            $maxExpr = "CAST(SUBSTR(case_no, {$suffixStart}) AS INTEGER)";
        } else {
            $numericGuard = "SUBSTRING(case_no, {$suffixStart}) REGEXP '^[0-9]+$'";
            $maxExpr = "CAST(SUBSTRING(case_no, {$suffixStart}) AS UNSIGNED)";
        }

        $maxNum = (int) DB::table('support_cases')
            ->where('tenant_id', $tenantId)
            ->where('case_no', 'like', $prefix.'%')
            ->whereRaw($numericGuard)
            ->max(DB::raw($maxExpr));

        return $prefix.str_pad((string) ($maxNum + 1), 4, '0', STR_PAD_LEFT);
    }
}
