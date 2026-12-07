# GitHub Release Sync Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Add an administrator-only, idempotent action that registers every missing nanmonee-node GitHub Release without changing existing release records.

**Architecture:** A focused service reads the configured GitHub Releases API and each missing release's fixed `SHA256SUMS`, validates all required assets and digests, then inserts approved candidates in a transaction. The existing controller and Blade page expose the action; no schema, JavaScript, scheduler, webhook or dependency is added.

**Tech Stack:** PHP 8.5, Laravel 13 HTTP client, Eloquent, Blade, PHPUnit, SQLite and PostgreSQL.

**Spec:** `docs/superpowers/specs/2026-11-30-github-release-sync-design.md`; the user selected sync-all and explicitly requested implementation, commit, push and gc-tyo deployment.

## Global Constraints

- Default source is `https://github.com/arukas/nanmonee-node/releases`; use the corresponding REST API and never parse its HTML.
- Include prereleases, exclude drafts, and import only valid `node-v` tags accepted by `NodeRelease::VERSION_PATTERN`.
- Existing records, including retired records and custom mirrors, must remain byte-for-byte unchanged.
- Never assign a VPS target or execute an upgrade during synchronization.
- Follow PSR-12/`pint.json`, run PHP through tamadock, and pass both database suites before release.
- Do not include the pre-existing untracked `docs/superpowers/plans/2026-11-28-ui-refinement.md` in the feature commit.

## Review Focus

- GitHub prereleases are normal inputs: import them while ignoring drafts; pin in Task 1's import test.
- Existing or retired versions must not trigger `SHA256SUMS` requests or updates; pin in Task 1's idempotence test.
- Missing, duplicate, oversized or malformed digest assets must not create records; pin in Task 1's validation tests.
- API/list failures must produce no writes and a visible admin error; pin in Tasks 1 and 2.
- Repeated clicks must not create duplicates or spend GitHub quota; pin database idempotence in Task 1 and cooldown in Task 2.

---

### Task 1: GitHub release collection and registration

**Files:**
- Create: `app/Services/GitHubReleaseSync.php`
- Modify: `config/node-release.php`
- Modify: `app/Models/NodeRelease.php` only if a source-URL helper belongs beside `githubDownloadBase()`
- Test: `tests/Feature/GitHubReleaseSyncTest.php`

**Interfaces:**
- Produces: `GitHubReleaseSync::sync(): array{imported: list<string>, existing: list<string>, skipped: list<array{version: string, reason: string}>}`.
- Throws `RuntimeException` with an administrator-safe Chinese message when the Release list cannot be retrieved; individual malformed releases are returned as `skipped` instead.

- [ ] **Step 1: Write failing HTTP-faked tests** for a prerelease with all four assets, two API pages, a repeat run, an existing retired/custom release, draft and malformed tags, missing assets, malformed/duplicate/oversized `SHA256SUMS`, HTTP/connection failures, and the three exact digest mappings/download URLs.
- [ ] **Step 2: Run the focused test and confirm the service is missing.**
  Run from tamadock: `rtk docker compose -p tamadock exec -T --workdir /var/www/nanmonee workspace php artisan test tests/Feature/GitHubReleaseSyncTest.php`.
- [ ] **Step 3: Implement the service and source configuration.** Derive API/download URLs from the existing owner/repository/tag-prefix config, set explicit HTTP timeouts, paginate until a short page, ignore drafts, skip existing versions before downloading assets, validate the fixed four asset names, bound `SHA256SUMS` reads to 64 KiB, and parse the three unique lowercase SHA-256 entries. Finish all network reads before one transaction inserts still-missing candidates with source notes and `is_active=true`.
- [ ] **Step 4: Run the focused test and Pint.** Expect all new service cases to pass and formatting to be clean.

### Task 2: Administrator action and release-page feedback

**Files:**
- Modify: `app/Http/Controllers/VpsUpgradeController.php`
- Modify: `routes/web.php`
- Modify: `resources/views/releases/index.blade.php`
- Modify: `resources/views/partials/feedback.blade.php` only if skipped-item feedback belongs in the shared partial
- Test: `tests/Feature/GitHubReleaseSyncTest.php` and `tests/Feature/VpsUpgradeTest.php`

**Interfaces:**
- Consumes: `GitHubReleaseSync::sync()` from Task 1.
- Produces: `POST /releases/sync` named `releases.sync`, redirecting to `releases.index` with a summary and optional skipped-reason feedback.

- [ ] **Step 1: Add failing request tests** for successful sync feedback, service failure feedback without writes, a 60-second cooldown, member/guest denial, and the source link plus sync form on `/releases`.
- [ ] **Step 2: Run the focused request tests and confirm `releases.sync` is absent.**
- [ ] **Step 3: Add the POST route/controller action and Blade form.** Reuse the existing `can:viewAny,Vps` release group and CSRF; inject the sync service, catch its safe runtime error, use `RateLimiter` for a 60-second cooldown, and display imported/existing/skipped counts and individual skipped reasons without adding JavaScript or CSS dependencies.
- [ ] **Step 4: Run both focused test files and Pint.** Expect success and no unrelated assertions to change.

### Task 3: Documentation, full verification, release and production acceptance

**Files:**
- Modify: `docs/modules/vps.md`
- Modify: `docs/agent-handoff.md` with a concise current-state handoff
- Modify: `docs/modules/production-runtime.md` and create the normal non-secret acceptance record only with actual deployment results

- [ ] **Step 1: Update the existing module documentation** with the sync source, safety rules and admin workflow; remove any statement that GitHub versions can only be entered manually.
- [ ] **Step 2: Run `composer format` and `composer format:check`, SQLite `composer test`, PostgreSQL `composer test:pgsql`, existing JS tests and the production Vite build.** All must pass on the final diff.
- [ ] **Step 3: Exercise the real service against the public GitHub API in a non-production context**, confirm the expected missing versions and existing-record preservation, then inspect the final diff for secrets and unrelated changes.
- [ ] **Step 4: Commit only this feature, its tests, plan/spec and documentation; push `master` with the existing signing convention.** Confirm the pushed commit matches local HEAD.
- [ ] **Step 5: Inspect the actual gc-tyo release baseline before packaging.** Preserve unrelated already-deployed UI work and do not silently publish unrelated master commits; prepare the smallest release that contains the current production behavior plus this accepted feature.
- [ ] **Step 6: Run `/usr/local/sbin/nanmonee-backup` and `/usr/local/sbin/nanmonee-check-backup <backup>`**, then deploy with shared `.env`/APP_KEY/storage/Valkey preserved, rebuild caches, atomically switch `current`, reload FPM and restore Horizon/scheduler. No migration is expected.
- [ ] **Step 7: Verify `/up`, authentication authorization, real GitHub synchronization, imported versions/digests, unchanged pre-existing release rows, and Horizon/scheduler/FPM health.** Record results and the retained rollback release, clean temporary acceptance artifacts, and leave production with no test-only records beyond the explicitly requested synchronized releases.
