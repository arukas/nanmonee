<?php

namespace Tests\Support;

use Illuminate\Support\Facades\DB;

/**
 * Make writes to a table fail, to prove a partially applied change rolls back.
 *
 * SQLite and PostgreSQL both support triggers, but not the same DDL. SQLite
 * uses a single-statement `CREATE TRIGGER ... BEGIN ... END` body with
 * `RAISE(ABORT)`, which PostgreSQL parses as a syntax error; PostgreSQL needs a
 * PL/pgSQL function referenced with `EXECUTE FUNCTION`.
 *
 * Both implementations are transactional DDL, so `RefreshDatabase` removes
 * them again with the rest of the test.
 */
final class DatabaseGuards
{
    /**
     * Make every INSERT into $table raise, as if the storage had failed.
     */
    public static function failInsertsInto(string $table): void
    {
        $function = 'reject_'.$table;

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::unprepared(<<<SQL
                CREATE FUNCTION {$function}() RETURNS trigger AS $$
                BEGIN
                    RAISE EXCEPTION 'simulated storage failure';
                END;
                $$ LANGUAGE plpgsql;
                SQL);
            DB::unprepared("CREATE TRIGGER {$function} BEFORE INSERT ON {$table} FOR EACH ROW EXECUTE FUNCTION {$function}()");

            return;
        }

        DB::unprepared("CREATE TRIGGER {$function} BEFORE INSERT ON {$table} BEGIN SELECT RAISE(ABORT, 'simulated storage failure'); END");
    }
}
