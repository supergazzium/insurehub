<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Allocator for `customers.customer_code` — `C` + 7 digits (e.g. C9901815).
 *
 * Extracted from CustomerController@nextCode so the agent portal can mint a
 * code server-side. The staff form asks the client for one (it shows the code
 * before saving); an agent opening a quote request shouldn't have to care, so
 * the portal path generates it here instead.
 *
 * Driver-aware: the original query used MySQL-only REGEXP / CAST AS UNSIGNED,
 * which fails under the sqlite test connection.
 */
final class CustomerNumbering
{
    public static function next(int $tenantId): string
    {
        // Match only strict `C\d+` codes; historical rows use legacy schemes
        // like `CUS-2020-042`, which would skew max().
        if (DB::connection()->getDriverName() === 'sqlite') {
            $numericGuard = "SUBSTR(customer_code, 2) GLOB '[0-9]*' AND SUBSTR(customer_code, 2) NOT GLOB '*[^0-9]*'";
            $maxExpr = 'CAST(SUBSTR(customer_code, 2) AS INTEGER)';
        } else {
            $numericGuard = "SUBSTRING(customer_code, 2) REGEXP '^[0-9]+$'";
            $maxExpr = 'CAST(SUBSTRING(customer_code, 2) AS UNSIGNED)';
        }

        $maxNum = (int) DB::table('customers')
            ->where('tenant_id', $tenantId)
            ->where('customer_code', 'like', 'C%')
            ->whereRaw($numericGuard)
            ->max(DB::raw($maxExpr));

        return 'C'.str_pad((string) ($maxNum + 1), 7, '0', STR_PAD_LEFT);
    }
}
