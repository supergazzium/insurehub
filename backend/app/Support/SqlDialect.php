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
}
