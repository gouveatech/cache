# GT-FRAMEWORK-015 — Cache and Locks

> Retomada
> Feito e provado: local candidate committed as `373d837f3c258ea7d5d478bee7bddb1fc9fa4d79`; regression suite, lint, PHPStan, Composer metadata, examples, junction smoke, Code Audit, and benchmarks passed; initial `git-meta` found zero issues.
> Decisões: tenant IDs come from trusted caller context; safe codec avoids object hydration; HMAC codec is not encryption; array and file scopes are explicit.
> Bloqueio/próximo passo: the public GitHub repository is empty and has no `main` ref yet; finish GCM browser login, push, locked audit, and CI when HTTPS connectivity permits.

## Status

The candidate implementation is complete locally. No tag, release, or Packagist publication was created. A read-only GitHub repository lookup confirmed that `gouveatech/cache` exists, is public and empty, and has no `main` branch ref yet. The working branch is `main`; initial local commit `373d837f3c258ea7d5d478bee7bddb1fc9fa4d79` is not pushed. The mission cannot receive the expected final verdict yet because GCM browser login and Git push have not completed, no CI ran, and the locked Composer audit could not be performed.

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

## Security and operational limits

- Cache storage is trusted infrastructure. `SafeValueCodec` has no MAC; HMAC-authenticated values do not encrypt data and do not protect a compromised key. The complete storage envelope, tenant context, and storage permissions remain the application's responsibility.
- File paths are canonicalized and checked against the configured root; entry and lock symlinks are rejected; writes use same-directory temporary files and rename under process locks. A hostile process with concurrent write access to the same root can race PHP filesystem checks, so the root must be private. A Windows junction-root smoke test passed locally.
- Lease ownership is checked atomically, but leases are not fencing tokens. A paused holder may continue work after its lease expires. Consumers need transactional checks or idempotency where stale side effects matter.
- A positive `waitSeconds` bounds retry attempts and late success is released. PHP cannot interrupt an in-flight PDO, Redis, or filesystem operation; configure the backend's own timeout. Distributed hosts also need synchronized clocks.
- The array driver has fixed in-process limits. Persistent filesystem, database, and Redis total capacity and retention remain deployment-managed.

## Verification performed

Environment: Windows, PHP 8.5.13; PHPUnit 10.5.67 and PHPStan 2.4.0 were invoked from an already installed sibling-package tool directory. The cache package's Composer dependencies were not installed because Packagist was unreachable; local PHPUnit bootstrap therefore used the repository's PSR contract stubs. The real PSR interfaces and dependency solver must still be verified in CI.

- `composer validate --strict`: passed. Composer printed its normal warning that an untagged root package defaults to version `1.0.0`.
- PHP lint (`php scripts/lint.php`): passed for source, tests, examples, benchmarks, and scripts.
- PHPUnit: **30 tests, 122 assertions, passed**. This included the SQLite PDO driver, real child-process file-lock contention, file-symlink checks, and regressions listed above.
- PHPStan maximum level: passed with no errors.
- `composer demo` and `composer demo-lock`: passed.
- `tests/windows-junction-smoke.ps1`: passed; FileStore rejected a real Windows junction root in an isolated temporary path. The first rerun exposed incorrect PowerShell-to-PHP quoting in the smoke command; only the test invocation was corrected, then the junction rejection passed.
- Code Audit `scan --changed`: 68 files scanned, **0 findings**.
- `composer audit --locked`: blocked because there is no local `composer.lock`. `composer install` could not resolve dependencies because `repo.packagist.org:443` was unreachable through the configured local proxy.
- The real MySQL and Redis integration CI job was not run. PDO MySQL and SQLite are installed locally; the Redis PHP extension is absent.
- GitHub CI was not triggered because the GitHub remote could not be reached.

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

A GCM browser-login attempt previously returned exit 255. A later authorized browser-login process was started with helper output suppressed and is still awaiting completion; no code or credential was exposed. A credential-free HTTPS probe and `git fetch origin` failed through the configured proxy at `127.0.0.1:443`. A separate read-only GitHub API lookup confirms the repository is empty and `main` does not yet exist. `git-meta --range 373d837^!` checked the initial commit and found zero issues; the prescribed `origin/main..HEAD` range is unavailable until the first push creates that ref. Commit `373d837f3c258ea7d5d478bee7bddb1fc9fa4d79` is local and not pushed. No CI result can be reported yet.

## Remaining verification

1. Complete GCM browser login without exposing helper output and restore local HTTPS access to GitHub and Packagist.
2. Push the initial authorized-identity commit `373d837f3c258ea7d5d478bee7bddb1fc9fa4d79` to the confirmed empty repository; do not force any ref.
3. Run `composer update` and `composer audit --locked`, full integration tests with real MySQL and Redis, and the PHP 8.1–8.5 Ubuntu/Windows CI matrix.
4. After pushing, verify the remote SHA, run the final empty-range `git-meta` check, record CI evidence, and update the report.
