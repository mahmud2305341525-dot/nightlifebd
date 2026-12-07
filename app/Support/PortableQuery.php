<?php

namespace App\Support;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

class PortableQuery
{
    /** Escape SQL LIKE/ILIKE wildcard and escape characters using `!` as escape char. */
    public static function escapeLike(string $value): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
    }

    /** Return driver-appropriate case-insensitive LIKE operator (`ilike` on pgsql, `like` otherwise). */
    public static function likeOperator(?ConnectionInterface $connection = null): string
    {
        $driver = ($connection ?? DB::connection())->getDriverName();

        return $driver === 'pgsql' ? 'ilike' : 'like';
    }

    /**
     * Apply a portable, wildcard-escaped, case-insensitive substring match (`%term%`).
     * Skips filtering when the trimmed search value is empty.
     *
     * @template TQuery of QueryBuilder|EloquentBuilder|Relation
     *
     * @param  TQuery  $query
     * @return TQuery
     */
    public static function whereContains(
        QueryBuilder|EloquentBuilder|Relation $query,
        string $column,
        ?string $value,
        string $boolean = 'and'
    ): QueryBuilder|EloquentBuilder|Relation {
        $needle = trim((string) $value);
        if ($needle === '') {
            return $query;
        }

        $connection = $query->getConnection();
        $grammar = $query instanceof Relation
            ? $query->getQuery()->getGrammar()
            : $query->getGrammar();
        $wrapped = $grammar->wrap($column);
        $operator = self::likeOperator($connection);
        $pattern = '%'.self::escapeLike($needle).'%';

        $query->whereRaw("{$wrapped} {$operator} ? ESCAPE '!'", [$pattern], $boolean);

        return $query;
    }

    /**
     * Apply a portable `OR` case-insensitive substring match (`%term%`).
     *
     * @template TQuery of QueryBuilder|EloquentBuilder|Relation
     *
     * @param  TQuery  $query
     * @return TQuery
     */
    public static function orWhereContains(
        QueryBuilder|EloquentBuilder|Relation $query,
        string $column,
        ?string $value
    ): QueryBuilder|EloquentBuilder|Relation {
        return self::whereContains($query, $column, $value, 'or');
    }

    /** Portable boolean truth predicate (`col IS TRUE` on pgsql, `col = 1` on SQLite/MySQL/MariaDB). */
    public static function isTrue(string $column, ?ConnectionInterface $connection = null): string
    {
        $conn = $connection ?? DB::connection();
        $wrapped = $conn->getQueryGrammar()->wrap($column);

        return $conn->getDriverName() === 'pgsql'
            ? "{$wrapped} IS TRUE"
            : "{$wrapped} = 1";
    }

    /** Portable calendar date extraction (`CAST(col AS DATE)` on pgsql, `DATE(col)` on SQLite/MySQL/MariaDB). */
    public static function dateColumnExpr(string $column, ?ConnectionInterface $connection = null): string
    {
        $conn = $connection ?? DB::connection();
        $wrapped = $conn->getQueryGrammar()->wrap($column);

        return $conn->getDriverName() === 'pgsql'
            ? "CAST({$wrapped} AS DATE)"
            : "DATE({$wrapped})";
    }
}
