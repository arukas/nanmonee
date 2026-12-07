<?php

namespace Tests\Support;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Assertions about statements the database is expected to refuse.
 *
 * SQLite reports these as free-form text and lets the transaction carry on;
 * PostgreSQL reports SQLSTATE codes and poisons the transaction until it is
 * rolled back. Tests that poke a constraint directly therefore need both a
 * portable message check and a savepoint, otherwise the first expected failure
 * turns every following query in the same test into "current transaction is
 * aborted" and the real assertion never runs.
 */
trait AssertsDatabaseRestrictions
{
    /**
     * Run a statement the database must reject and return its error.
     *
     * The statement runs as a nested transaction, which PostgreSQL implements
     * as a savepoint: rolling back to it clears the aborted state so the rest
     * of the test can keep using the connection. On SQLite the nesting is
     * inert, so the same test body works unchanged on both drivers.
     */
    protected function assertDatabaseRestricts(callable $statement, string $message = 'The database must reject this statement.'): QueryException
    {
        try {
            DB::transaction($statement);
        } catch (QueryException $exception) {
            return $exception;
        }

        $this->fail($message);
    }

    /**
     * Assert the error is a foreign-key restriction, whichever driver raised it.
     */
    protected function assertForeignKeyRestriction(QueryException $exception): void
    {
        $this->assertMatchesRegularExpression(
            '/FOREIGN KEY constraint failed|violates foreign key constraint|violates RESTRICT setting/i',
            $exception->getMessage(),
        );
    }

    /**
     * Assert the error is a uniqueness violation, whichever driver raised it.
     */
    protected function assertUniqueViolation(QueryException $exception): void
    {
        $this->assertMatchesRegularExpression(
            '/UNIQUE constraint failed|duplicate key value violates unique constraint/i',
            $exception->getMessage(),
        );
    }

    /**
     * Assert the error is a CHECK-constraint violation, whichever driver raised it.
     */
    protected function assertCheckViolation(QueryException $exception): void
    {
        $this->assertMatchesRegularExpression(
            '/CHECK constraint failed|violates check constraint/i',
            $exception->getMessage(),
        );
    }
}
