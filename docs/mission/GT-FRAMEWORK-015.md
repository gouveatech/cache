# GT-FRAMEWORK-015 — Cache and Locks

> Retomada
> Feito e provado: local candidate committed as `373d837f3c258ea7d5d478bee7bddb1fc9fa4d79`; regression suite, lint, PHPStan, Composer metadata, examples, junction smoke, Code Audit, and benchmarks passed; initial `git-meta` found zero issues.
> Decisões: tenant IDs come from trusted caller context; safe codec avoids object hydration; HMAC codec is not encryption; array and file scopes are explicit.
> Bloqueio/próximo passo: CI run `50713208773` passed Ubuntu and MySQL/Redis, but Windows exposed `php -r` quoting in the junction smoke; a file-based probe now passes locally, pending push and CI rerun.

## Status

The candidate is implemented locally. No tag, release, or Packagist publication was created. The compatibility and guard-test corrections are pushed; public `main` currently matches `8172b5d9b9f7efdced071df0c8bc65b57ede9f42`. CI run `50713208773` passed all Ubuntu jobs and real MySQL/Redis integration, but all Windows jobs failed in the junction smoke due to inline PHP quoting. A file-based probe now passes locally; this last correction is not yet pushed, so the mission remains open pending a green Windows rerun.

## Architecture and contracts

- `CachePool` implements PSR-6, and `Psr16Cache` adapts that pool to PSR-16. Both contracts use shared byte-store and value-codec abstractions while keeping deferred-save behavior in the pool.
- `ArrayStore`, `FileStore`, `PdoStore` (SQLite/MySQL), and optional `RedisStore` expose immutable capability descriptions. Redis requires an injected compatible PhpRedis client; PDO drivers require an injected PDO connection.
- `SafeValueCodec` supports bounded scalar, binary-string, and acyclic-array values without object hydration. `AuthenticatedPhpCodec` verifies an HMAC before PHP unserialization; it does not encrypt. Applications must keep its key outside cache data and use the same key in authorized readers.
- Namespaces are encoded and hashed before storage keys are derived. `CacheNamespace::tenant()` separates data but does not authenticate a tenant; callers must supply an ID from trusted request or work-unit context.
- Namespace and tag invalidation use atomic version counters. Drivers do not flush an entire Redis database.
- Lock backends expose atomic owner-based acquire, renew, and release operations. Array locks are process local; file locks coordinate processes on a validated local filesystem; PDO/MySQL and Redis can coordinate hosts when all participants use the same service.
- The optional Core provider registers pool and PSR-16 adapter factories with scoped lifetime. It has no Core dependency in the standalone package. The published DataLayer `Connection` keeps PDO private, so consumers must supply a separate PDO or an application adapter; no DataLayer contract was changed.

## Defects found and corrected

1. Pool ownership used `spl_object_id()`, which PHP can recycle after a pool is destroyed. A stale item could then be accepted by a later pool, including a different tenant namespace. Pool items now hold a unique object identity token; a regression searches for recycled pool IDs and verifies cross-pool saves remain rejected.
2. Default drivers allowed 1 MiB while the codecs can emit a 1 MiB payload that is base64-wrapped in the cache envelope. A 700 kB scalar therefore failed under otherwise default settings. All driver defaults now allow a 2 MiB envelope, with a round-trip regression.
3. FileStore created one persistent lock file per distinct key. Entry and version operations now use separate fixed sets of 256 shards, bounding lock-file count while serializing colliding shards. A 300-key regression verifies the entry-lock set stays at or below 256 files.
4. PHP coerces numeric-string keys in arrays to integers, so PSR-16 `setMultiple(['3' => ...])` was rejected. Integer map keys are normalized to decimal strings and covered by a regression; returned multiple-read iterables preserve numeric-looking string keys.
5. The Composer `demo-lock` script targeted a nonexistent file. It now runs the distributed `examples/locks.php` example.
6. A synchronous backend could return a successful acquisition after a positive lock wait deadline and the manager would return a lease. Late success is now released before returning `null`; failure to confirm release raises `LockException`. A delayed-provider regression covers this path.
7. CI on PHP 8.1–8.4 rejected an arrow callback typed as standalone `null` in `CachePool::deleteItem()`. It now uses a regular `void` closure supported by PHP 8.1, with a deletion regression test.
8. The Linux symlinked-guard regression pre-hashed the lock name before calling `FileLockBackend`, so it planted a symlink for a different guard shard. The test now passes the original name, exercising the intended guard path; the backend already rejected the correct symlink path.
9. Windows PowerShell versions passed different escaping to `php -r` in the junction smoke, causing the probe to parse differently in CI. The smoke now invokes a small PHP probe file and distinguishes probe failure from an accepted junction; the local Windows run passes.

## Security and operational limits

- Cache storage is trusted infrastructure. `SafeValueCodec` has no MAC; HMAC-authenticated values do not encrypt data and do not protect a compromised key. The complete storage envelope, tenant context, and storage permissions remain the application's responsibility.
- File paths are canonicalized and checked against the configured root; entry and lock symlinks are rejected; writes use same-directory temporary files and rename under process locks. A hostile process with concurrent write access to the same root can race PHP filesystem checks, so the root must be private. A Windows junction-root smoke test passed locally.
- Lease ownership is checked atomically, but leases are not fencing tokens. A paused holder may continue work after its lease expires. Consumers need transactional checks or idempotency where stale side effects matter.
- A positive `waitSeconds` bounds retry attempts and late success is released. PHP cannot interrupt an in-flight PDO, Redis, or filesystem operation; configure the backend's own timeout. Distributed hosts also need synchronized clocks.
- The array driver has fixed in-process limits. Persistent filesystem, database, and Redis total capacity and retention remain deployment-managed.

## Verification performed

Environment: Windows, PHP 8.5.13; PHPUnit 10.5.67 and PHPStan 2.4.0 were installed from the package's declared development dependencies using Composer `dist`. The installed PSR interfaces were used for this verification; the local fallback stubs remain available for isolated bootstrap tests.

- `composer validate --strict`: passed.
- PHP lint (`php scripts/lint.php`): passed for source, tests, examples, benchmarks, and scripts.
- PHPUnit after CI corrections: **31 tests, 125 assertions, passed**. This included the SQLite PDO driver, real child-process file-lock contention, file-symlink checks, and the new delete-item regression.
- PHPStan maximum level: passed with no errors.
- `composer demo` and `composer demo-lock`: passed.
- `tests/windows-junction-smoke.ps1`: passed; FileStore rejected a real Windows junction root in an isolated temporary path. The first rerun exposed incorrect PowerShell-to-PHP quoting in the smoke command; only the test invocation was corrected, then the junction rejection passed.
- The final local junction smoke uses `tests/Support/windows-junction-probe.php` and passed under Windows PowerShell; PHP lint and PHPStan include this probe.
- Code Audit `scan --changed`: **69 files scanned, 0 findings** before the first commit; the report-only follow-up scan also passed with 0 findings.
- `composer install --prefer-dist`: passed and resolved the declared dependencies. The generated `composer.lock` and `vendor/` are ignored local artifacts.
- `composer audit --locked`: passed; **no security vulnerability advisories found**.
- The real MySQL and Redis integration CI job was not run. PDO MySQL and SQLite are installed locally; the Redis PHP extension is absent.
- GitHub CI run [`50712192622`](https://github.com/gouveatech/cache/actions/runs/50712192622) failed before the PHP compatibility and symlink-test corrections. Run [`50713208773`](https://github.com/gouveatech/cache/actions/runs/50713208773) passed all five Ubuntu PHP versions and real MySQL/Redis integration; all five Windows jobs failed only at the junction smoke's PowerShell/PHP inline quoting. The file-based probe passes locally; the final Windows CI rerun is pending.

## Benchmark

Command: `php benchmarks/run.php`; Windows PHP 8.5.13; 100,000 operations per single-item case and 10,000 calls for ten-key reads. Rates are local measurements, not comparisons with other libraries. The benchmark reports process peak memory, not per-case memory deltas.

| Case | Iterations | Elapsed | Rate | Process peak memory |
| --- | ---: | ---: | ---: | ---: |
| Cache hit | 100,000 | 2.017626 s | 49,563 ops/s | 2 MiB |
| Cache miss | 100,000 | 0.503610 s | 198,566 ops/s | 2 MiB |
| Cache write | 100,000 | 3.295135 s | 30,348 ops/s | 2 MiB |
| Ten-key multiple read | 10,000 calls | 1.361478 s | 7,345 calls/s | 2 MiB |
| Array lock acquire/release | 100,000 | 0.733612 s | 136,312 ops/s | 2 MiB |
| File-lock process contention | 4 × 250, 1,000 successful operations | 13.325583 s | 75 ops/s | 2 MiB |

## Authentication and publication checkpoint

The accessible GT-FRAMEWORK-014 session records contain mission context but no terminal/tool command records for that execution. I cannot identify or attribute the credential-exposing command from those records, and I did not inspect stored credentials. The effective Git credential helper is GCM (`manager`); GitHub CLI is not installed. The owner confirmed revoking the GCM OAuth authorization.

A GCM browser-login attempt previously returned exit 255. A later authorized browser-login process was started with helper output suppressed and remains active; no code or credential was exposed. Non-forced pushes through the configured HTTPS Git credential helper succeeded through SHA `8172b5d9b9f7efdced071df0c8bc65b57ede9f42`. The browser-login process completion itself is unverified. Accessible GT-FRAMEWORK-014 session records contain mission text but no terminal/tool command records, so the command that exposed the credential cannot be identified or attributed. `git-meta` found zero findings for each committed SHA checked. The final junction-probe correction remains local pending push and CI.

## Remaining verification

1. Commit and push the file-based Windows junction probe correction; do not force any ref.
2. Confirm green PHP 8.1–8.5 Ubuntu/Windows CI and successful MySQL/Redis integration jobs.
3. Verify the remote SHA, run final `git-meta`, and record the correction SHA and CI evidence in this report.
