import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { pathToFileURL } from 'node:url';

const restricted = [
    /(^|\/)(AGENTS\.local\.md|\.env(?!\.example$)(?:\..*)?|auth\.json)$/,
    /^docs\/(acceptance|deploy|local)\//,
    /^docs\/modules\/(backup-and-release|node-test-environment|production-[^/]+)\.md$/,
    /^tests\/Support\/production-runtime-check\.php$/,
    /(^|\/)(vendor|node_modules|__pycache__|\.alma-snapshots|\.cache|\.build-t36)(\/|$)/,
    /^public\/(build|hot|storage|fonts-manifest\.dev\.json)(\/|$)/,
    /^(storage|bootstrap\/cache)\/(?!(?:.*\/)?\.gitignore$)/,
    /(^|\/)(_ide_helper(?:_models)?\.php|\.phpstorm\.meta\.php|\.phpunit\.result\.cache)$/,
    /\.(sqlite3?|sqlite-(wal|shm|journal)|log|pyc)$/i,
];

export function restrictedPath(path) {
    return restricted.some(pattern => pattern.test(path));
}

export function sqliteViolations(path, source) {
    if (!path.startsWith('tests/') || path.startsWith('tests/Support/') || !path.endsWith('.php')) return [];

    const sql = /\b(?:sqlite_(?:master|schema|sequence|temp_master|temp_schema)|rowid|_rowid_|last_insert_rowid|pragma)\b|\bcreate\s+(?:temp(?:orary)?\s+)?trigger\b|\braise\s*\(\s*(?:abort|fail|ignore|rollback)\b/gi;
    const errors = [];
    for (const match of source.matchAll(sql)) {
        const line = source.slice(0, match.index).split('\n').length;
        // This command test explicitly opens its own temporary legacy SQLite file.
        if (path === 'tests/Feature/NodeRebuildCommandTest.php' && match[0] === 'sqlite_sequence'
            && source.split('\n')[line - 1].trim() === "$this->assertSame(42, (int) DB::table('sqlite_sequence')->where('name', 'nodes')->value('seq'));") continue;
        errors.push(`${path}:${line} move ${match[0]} to tests/Support/`);
    }
    return errors;
}

function tracked(...options) {
    return execFileSync('git', ['ls-files', '-z', ...options], { encoding: 'utf8' }).split('\0').filter(Boolean);
}

if (process.argv[1] && import.meta.url === pathToFileURL(resolve(process.argv[1])).href) {
    // Use only repository ignore rules, independent of the developer's global excludes.
    const ignored = new Set(tracked('--cached', '--ignored', '--exclude-per-directory=.gitignore'));
    for (const path of tracked()) {
        if (ignored.has(path) || restrictedPath(path)) {
            console.error(`Private or generated file tracked: ${path}`);
            process.exitCode = 1;
        } else if (path.startsWith('tests/') && path.endsWith('.php')) {
            for (const error of sqliteViolations(path, readFileSync(path, 'utf8'))) {
                console.error(error);
                process.exitCode = 1;
            }
        }
    }
}
