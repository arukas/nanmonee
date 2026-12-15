#!/bin/sh
# Run the PHPUnit suite against a second database driver.
#
# The default `php artisan test` uses the in-memory SQLite that phpunit.xml
# declares. SQLite is permissive in ways PostgreSQL is not - it ignores a
# declared varchar length, it stores a CHECK as written, and it has no
# sqlite_master equivalent on the other side - so a suite that only ever runs on
# SQLite can pass while production rejects the same statement.
#
# Usage, from the repository root inside the workspace container:
#   composer test:pgsql
# The connection is described by the PG* variables below; they match the
# tamadock postgres service. Only the dedicated database may be reset.
set -eu

: "${PGHOST:=postgres}"
: "${PGPORT:=5432}"
: "${PGDATABASE:=nanmonee_test}"
: "${PGUSER:=default}"
: "${PGPASSWORD:=secret}"

# Fail before booting Artisan. Pin the cache path so dotenv cannot redirect it.
export APP_CONFIG_CACHE="$PWD/bootstrap/cache/config.php"
if [ "$PGDATABASE" != nanmonee_test ] || [ -f "$APP_CONFIG_CACHE" ]; then
    printf '%s\n' 'Refusing migrate:fresh without nanmonee_test and uncached configuration.' >&2
    exit 1
fi

export APP_ENV=testing
export DB_CONNECTION=pgsql
export DB_HOST="$PGHOST"
export DB_PORT="$PGPORT"
export DB_DATABASE="$PGDATABASE"
export DB_USERNAME="$PGUSER"
export DB_PASSWORD="$PGPASSWORD"
export DB_URL=
# The suite does not need Valkey for these cases and must not touch the
# developer's real queues while running them.
export CACHE_STORE=array
export SESSION_DRIVER=array
export QUEUE_CONNECTION=sync

# Recreate the schema so a run never inherits the previous one's tables.
# `migrate` creates the database itself when it is missing (PG SQLSTATE
# 08006), so a fresh checkout needs no manual `createdb`.
php artisan migrate:fresh --force --no-interaction >/dev/null

exec php artisan test "$@"
