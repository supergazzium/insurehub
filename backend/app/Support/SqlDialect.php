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
     * Whole completed years from date $a to date $b (MySQL TIMESTAMPDIFF(YEAR,…)).
     * Both are date/datetime SQL expressions. On sqlite: year delta minus 1 when
     * $b's month-day precedes $a's (an incomplete final year), matching MySQL.
     */
    public static function yearsBetween(string $a, string $b, ?string $connection = null): string
    {
        if (! self::isSqlite($connection)) {
            return "TIMESTAMPDIFF(YEAR, $a, $b)";
        }

        return "(CAST(strftime('%Y', $b) AS INTEGER) - CAST(strftime('%Y', $a) AS INTEGER)"
            ." - (CASE WHEN strftime('%m-%d', $b) < strftime('%m-%d', $a) THEN 1 ELSE 0 END))";
    }

    /**
     * Add a (possibly expression-valued) number of whole years to a date.
     * MySQL DATE_ADD(d, INTERVAL (expr) YEAR) / sqlite DATE(d, (expr)||' years').
     */
    public static function dateAddYears(string $dateExpr, string $yearsExpr, ?string $connection = null): string
    {
        return self::isSqlite($connection)
            ? "DATE($dateExpr, ($yearsExpr) || ' years')"
            : "DATE_ADD($dateExpr, INTERVAL ($yearsExpr) YEAR)";
    }

    /** The DATE part of a date/datetime expression. DATE(x) is valid on both
     *  MySQL and sqlite; wrapped here so the intent reads clearly at call sites. */
    public static function dateOf(string $expr): string
    {
        return "DATE($expr)";
    }

    /** Format a date expression as 'YYYY-MM'. MySQL DATE_FORMAT / sqlite strftime. */
    public static function yearMonth(string $dateExpr, ?string $connection = null): string
    {
        return self::isSqlite($connection)
            ? "strftime('%Y-%m', $dateExpr)"
            : "DATE_FORMAT($dateExpr, '%Y-%m')";
    }

    /** Portable conditional: MySQL IF(c,a,b) / sqlite CASE WHEN c THEN a ELSE b END. */
    public static function ifThen(string $cond, string $then, string $else, ?string $connection = null): string
    {
        return self::isSqlite($connection)
            ? "(CASE WHEN $cond THEN $then ELSE $else END)"
            : "IF($cond, $then, $else)";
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
