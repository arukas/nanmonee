<?php

namespace Tests\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A whole-database "nothing changed" fingerprint.
 *
 * The rollback assertions in the subscription and guide tests compare every row
 * of every table before and after a request. That means enumerating tables and
 * ordering rows in a way both drivers agree on:
 *
 * - `sqlite_master` does not exist on PostgreSQL, so the table list comes from
 *   Laravel's schema introspection instead.
 * - `rowid` is SQLite-only. Ordering by a table's primary key reproduces the
 *   same insert order for the auto-incrementing tables these assertions care
 *   about, and ordering a pivot by all of its columns keeps it deterministic.
 *
 * Without this the tests only ever guarded SQLite, which is how a
 * seventeen-character audit action passed every local run and failed in
 * production.
 */
final class DatabaseSnapshot
{
    /** Laravel's own bookkeeping never carries business state under test. */
    private const array IGNORED_TABLES = ['migrations'];

    /**
     * @return array<string, string>
     */
    public static function take(array $ignored = []): array
    {
        $snapshot = [];

        foreach (array_diff(self::tables(), $ignored) as $table) {
            $snapshot[$table] = DB::table($table)->orderByRaw(self::ordering($table))->get()->toJson();
        }

        return $snapshot;
    }

    /**
     * @return list<string>
     */
    private static function tables(): array
    {
        $tables = array_column(DB::getSchemaBuilder()->getTables(), 'name');
        $tables = array_values(array_diff($tables, self::IGNORED_TABLES));
        sort($tables);

        return $tables;
    }

    /**
     * A deterministic ORDER BY for any table, whether it has an `id` or is a
     * bare pivot keyed only by its foreign keys.
     */
    private static function ordering(string $table): string
    {
        $columns = Schema::getColumnListing($table);

        if (in_array('id', $columns, true)) {
            return '"id"';
        }

        return implode(', ', array_map(fn (string $column): string => '"'.$column.'"', $columns));
    }
}
