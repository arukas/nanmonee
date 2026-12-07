<?php

namespace Tests\Support;

use Illuminate\Support\Facades\DB;

/**
 * Give PostgreSQL the id sequence SQLite gets for free.
 *
 * `RefreshDatabase` wraps each test in a transaction and rolls it back, which
 * discards the rows but not the sequences: `nextval()` is deliberately
 * non-transactional. An in-memory SQLite database is rebuilt from scratch for
 * every test, so its ids always start at one. Tests that pin ids — an export
 * fixture tagged `node-1`, a node API fixture naming users 2 and 3, a
 * pagination assertion expecting a first page of ids 16..1 — therefore pass on
 * SQLite and fail on PostgreSQL purely because of which test ran before.
 *
 * `ALTER SEQUENCE ... RESTART` *is* transactional, so resetting inside the
 * test's own transaction gives every test the same starting point and undoes
 * itself on rollback.
 */
final class Sequences
{
    public static function reset(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql' || DB::transactionLevel() === 0) {
            return;
        }

        DB::unprepared(<<<'SQL'
            DO $$
            DECLARE sequence_name text;
            BEGIN
                FOR sequence_name IN
                    SELECT c.relname
                    FROM pg_class c
                    JOIN pg_namespace n ON n.oid = c.relnamespace
                    WHERE c.relkind = 'S' AND n.nspname = current_schema()
                LOOP
                    EXECUTE format('ALTER SEQUENCE %I RESTART WITH 1', sequence_name);
                END LOOP;
            END
            $$
            SQL);
    }
}
