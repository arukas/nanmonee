import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import test from 'node:test';
import { restrictedPath, sqliteViolations } from '../../scripts/check-repository.mjs';

test('repository lint distinguishes private and generated paths from source files', () => {
    for (const path of [
        '.env', '.env.production', 'AGENTS.local.md', 'docs/local/server.md', 'docs/deploy/run.sh',
        'docs/acceptance/screen.png', 'docs/modules/production-runtime.md', 'tests/Support/production-runtime-check.php',
        'public/build/manifest.json', 'database/database.sqlite', 'storage/app/private/key',
        'bootstrap/cache/config.php', 'vendor/autoload.php', 'node_modules/foo/index.js', '_ide_helper.php',
    ]) assert.equal(restrictedPath(path), true, path);

    for (const path of ['.env.example', 'storage/app/.gitignore', 'bootstrap/cache/.gitignore', 'docs/guide/index.md']) {
        assert.equal(restrictedPath(path), false, path);
    }
});

test('SQLite-specific SQL belongs in test helpers', () => {
    for (const sql of ['sqlite_master', 'SQLite_schema', 'sqlite_sequence', 'ROWID', 'PRAGMA table_info(nodes)',
        'CREATE\nTRIGGER guard', 'create temporary trigger guard', 'RAISE (ABORT, "error")']) {
        const errors = sqliteViolations('tests/Feature/Nested/Example.php', `<?php\n${sql}`);
        assert.match(errors[0], /Example\.php:2 /);
        assert.deepEqual(sqliteViolations('tests/Support/DatabaseGuards.php', sql), []);
    }
    assert.deepEqual(sqliteViolations('tests/Feature/Example.php', 'select id from nodes order by id'), []);
});

test('PostgreSQL reset rejects other databases before running PHP', () => {
    for (const PGDATABASE of ['postgres', 'nanmonee', 'nanmonee_test_copy', 'other_test']) {
        const result = spawnSync('/bin/sh', ['scripts/test-pgsql.sh'], {
            env: { PGDATABASE, PATH: '/nonexistent' }, encoding: 'utf8',
        });
        assert.equal(result.status, 1);
        assert.match(result.stderr, /Refusing migrate:fresh/);
    }
});
