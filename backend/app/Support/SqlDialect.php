<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Tiny driver-portability helpers for raw SQL fragments whose syntax differs
 * between MySQL (production) and sqlite (the :memory: test connection).
 *
 * Without these, a query that is valid in production throws a bare syntax
 * error under tests (e.g. GROUP_CONCAT's SEPARATOR keyword is MySQL-only),
 * so the behaviour that query feeds into never gets exercised in CI.
 */
final class SqlDialect
{
    /**
     * Build a GROUP_CONCAT expression that works on both MySQL and sqlite.
     *
     *   MySQL : GROUP_CONCAT(<expr> SEPARATOR '<sep>')
     *   sqlite: GROUP_CONCAT(<expr>, '<sep>')
     *
     * @param  string  $expr       The column/expression to concatenate (already safe SQL).
     * @param  string  $separator  Literal separator; single quotes are escaped.
     * @param  string|null  $connection  Connection name to inspect (null = default).
     */
    public static function groupConcat(string $expr, string $separator = ',', ?string $connection = null): string
    {
        $sep = str_replace("'", "''", $separator);
        $driver = DB::connection($connection)->getDriverName();

        return $driver === 'sqlite'
            ? "GROUP_CONCAT($expr, '$sep')"
            : "GROUP_CONCAT($expr SEPARATOR '$sep')";
    }

    private static function isSqlite(?string $connection = null): bool
    {
        return DB::connection($connection)->getDriverName() === 'sqlite';
    }

    /** Today's date. MySQL CURDATE() / sqlite DATE('now'). */
    public static function currentDate(?string $connection = null): string
    {
        return self::isSqlite($connection) ? "DATE('now')" : 'CURDATE()';
    }

    /**
     * Whole-day difference `$a - $b` (positive when $a is later), matching
     * MySQL DATEDIFF($a, $b). On sqlite, JULIANDAY diff (both args are
     * date/datetime SQL expressions, not bound values).
     */
    public static function dateDiff(string $a, string $b, ?string $connection = null): string
    {
        return self::isSqlite($connection)
            ? "CAST(JULIANDAY($a) - JULIANDAY($b) AS INTEGER)"
            : "DATEDIFF($a, $b)";
    }

    /**
     * Row-wise maximum of two+ expressions. MySQL GREATEST(...) / sqlite MAX(...)
     * (sqlite's MAX is a scalar function with 2+ args; MySQL's MAX is aggregate-
     * only, so it needs GREATEST).
     */
    public static function greatest(string ...$exprs): string
    {
        // Driver read from the default connection; callers building reporting SQL
        // all run on the request's default connection.
        $fn = self::isSqlite() ? 'MAX' : 'GREATEST';

        return $fn.'('.implode(', ', $exprs).')';
    }

    /** Row-wise minimum. MySQL LEAST(...) / sqlite MIN(...). */
    public static function least(string ...$exprs): string
    {
        $fn = self::isSqlite() ? 'MIN' : 'LEAST';

        return $fn.'('.implode(', ', $exprs).')';
    }

    /**
     * Add (or subtract, with a negative $days) whole days to a date expression.
     * MySQL DATE_ADD(expr, INTERVAL n DAY) / sqlite DATE(expr, '+n day').
     */
    public static function dateAddDays(string $dateExpr, int $days, ?string $connection = null): string
    {
        if (self::isSqlite($connection)) {
            $sign = $days < 0 ? '-' : '+';

            return "DATE($dateExpr, '{$sign}".abs($days)." day')";
        }

        return "DATE_ADD($dateExpr, INTERVAL {$days} DAY)";
    }
}
