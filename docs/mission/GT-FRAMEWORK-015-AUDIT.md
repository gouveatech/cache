# GT-FRAMEWORK-015-AUDIT — Independent audit of gouveatech/cache v0.1.0 candidate

> Retomada
> Feito e provado: 10 defects confirmed by reproduction and corrected in `efb35bc`; CI run `50815432697` passed 11/11 jobs (PHP 8.1–8.5 Ubuntu/Windows, real MySQL 8.4 and Redis 7.4).
> Decisões: no new features; contract-level limits (HMAC replay, fencing, Redis eviction, global lock names) are documented, not coded around.
> Próximo passo: none inside this mission. No tag, release or Packagist publication was created.

## Verdict

**APROVADO** at `efb35bc`, after the corrections below. The audited candidate (`6a8ae27` functional, `2356604` head) was **not** approvable as delivered: it contained ten reproducible defects. All were corrected with regressions in a single round.

Scope audited: PSR-6/PSR-16 conformance, TTL, falsy values, deferred saves, namespaces/tags/tenants, codecs, Array/File/PDO(SQLite, MySQL)/Redis stores and lock backends, lease ownership, security boundaries, Core integration, installation by Composer. Real data of applications was not accessed.

## Defects found, evidence and correction

| # | Defect (evidence on `2356604`) | Correction (`efb35bc`) | Regression |
| --- | --- | --- | --- |
| 1 | A deferred item was returned by `getItem()` as a **miss that still returned its value** (`isHit()` false, `get()` 'x'), violating PSR-6 ("get() returns null when isHit() is false"); `hasItem()` was false; an expired deferred item was not handled. | `getItem()` returns a detached hit snapshot until expiry, a miss afterwards. | `testDeferredItemIsAHitUntilItExpiresAndTheReturnedItemIsDetached`; the old assertion that codified the defect was corrected. |
| 2 | Deferred items were lost when the pool was released (a scoped Core pool lost them when the work unit ended; reproduced with real Core). | `__destruct()` commits pending items; failures cannot be reported there, so `commit()` stays the observable path (documented). | `testDeferredItemsAreCommittedWhenThePoolIsReleased`; real-Core consumer now persists them. |
| 3 | `getItem()` on a hit then `set()` kept the **old tags and expiry** (expiry 100 s retained; PSR-16 `set()` over a PSR-6 tagged key vanished after `invalidateTag`). | `set()` drops inherited tags/expiry; explicit `tag()`/`expiresAt()`/`expiresAfter()` still apply in any order; re-saving an unchanged hit keeps metadata. | `testReplacingAValueDoesNotInheritTheTagsOrExpiryOfTheOldValue`, `testResavingAnUnchangedHitKeepsItsMetadata`, `testPsr16SetDoesNotKeepTagsFromAnEarlierPsr6Write`. |
| 4 | `SafeValueCodec` advertised depth 64 but failed beyond ~23 nested arrays (each level costs three JSON levels, limit was `maxDepth + 8`). | JSON depth derived from `maxDepth`. | `testSafeCodecHonoursItsConfiguredNestingDepth` (64 round-trips, 65 rejected). |
| 5 | `AuthenticatedPhpCodec::encode()` accepted values deeper than its `maxDepth`; `decode()` then failed, so the entry was **stored but permanently unreadable**. | `encode()` rejects them using a depth-bounded `unserialize` with `allowed_classes=false` (no object is instantiated). | `testAuthenticatedCodecRefusesValuesItCouldNeverReadBack`. |
| 6 | Leases used whole-second clock readings: a 1 s lease taken at `.900` was acquired by another owner 0.1 s later (every lease could be up to 1 s shorter than requested). | New internal `ClockMilliseconds`; manager and lease use millisecond precision. | `testSubSecondClockPositionDoesNotShortenTheLease`. |
| 7 | MySQL/MariaDB `PdoLockBackend::renew()` returned **false for a lease the caller still owned** when the new expiry equalled the stored one (rowCount counts changed rows). Reproduced on MariaDB 10.4: renew right after acquire → false. | On zero rows the row is verified by owner and exact expiry. | `testPdoLockRenewalSucceedsWhenTheStoredExpiryDoesNotChange` (SQLite) and the MySQL integration test. |
| 8 | On MySQL, owner and payload comparisons used the column collation (case-insensitive, padded): owner `ownera`/`OwnerA ` could **renew/release a lease owned by `OwnerA`**, and `deleteIfValue` could delete a different payload differing by case. Reproduced on MariaDB. | `CAST(... AS BINARY)` comparison for MySQL. With default random hex owners it was not exploitable; it was with a custom owner generator. | `testMySqlOwnerAndPayloadIdentityAreByteExactAndRenewalIsIdempotent` (real MySQL in CI). |
| 9 | `PdoStore`/`PdoLockBackend` ignored the return value of `execute()`: with `PDO::ERRMODE_SILENT` a failed write was reported as saved. | Every statement is checked; failure throws the library exception. | `testPdoStoreFailsLoudlyWhenTheConnectionDoesNotThrow` (fails on the old code). |
| 10 | `RedisStore` threw on an oversized/foreign entry on every read (other drivers treat it as a miss) and failed `set` for an effectively unbounded TTL (`expiresAfter(PHP_INT_MAX)` is explicitly supported by `CacheItem`). | Oversized entry is a miss and is replaced by the next put; TTL capped at 100 years. | `testRedisStoreTreatsAnOversizedForeignEntryAsAMiss` (fake client) and an unbounded-TTL assertion in the real-Redis test. |

Nine new or corrected tests fail on `2356604` (verified in a clean clone of that commit with the new tests copied in) and pass on `efb35bc`.

## Verified without defects

- PSR-16 semantics: null/false/0/''/arrays, TTL 0 and negative (delete), `DateInterval`, numeric-string keys, key validation (`{}()/\@:`, control, space), 3 MB payload rejected cleanly, 700 kB round trip, float/INF/NAN/int limits.
- Tenant/namespace isolation: encoded segments, hashed keys, tag versions scoped per namespace; cross-pool item rejection after id recycling. Isolation between work units confirmed with the real Core (two tenants, scoped pools, no leakage).
- FileStore: child-directory junction pointing outside the root rejected, nothing written outside; Windows junction-root smoke passes; 4 processes × 50 `incrementVersion` returned 200 unique values.
- Lock contention with the real clock and 4 processes × 40 acquisitions: file backend 160/160 and SQLite backend 158/158 critical sections, counters equal (no lost updates). A wrong owner cannot renew or release on Array, File, PDO (SQLite and MySQL after fix).
- Codec: HMAC verified before `unserialize`, tampered payload rejected, `false` round-trips, `SafeValueCodec` never hydrates objects.
- Isolated Composer consumer: `composer install` of `gouveatech/cache` and `gouveatech/core` v0.1.0 from clean clones, real `Application`, `CacheServiceProvider` scoped bindings, `Psr16Cache` resolved per work unit.

## Legitimate limitations (documented, not defects)

- The HMAC codec authenticates the serialized value only. It is not bound to key, namespace, tenant, expiry or tags, so a writer to the storage can replay a genuine entry elsewhere. Binding would change `ValueCodecInterface`; documented in `SECURITY.md` and `THREAT-MODEL.md`.
- Leases are not fencing tokens; Redis lock safety across failover and clock skew is out of scope (already documented).
- Redis version counters must not be evicted (`allkeys-*` policies); a counter reset could revive stale entries. Documented in README and threat model.
- Lock names are global to a backend; multi-tenant callers must include the trusted tenant in the name. Documented.
- File/PDO/Redis retention and capacity remain deployment-managed; orphan temporary files after a crash are possible.
- A PDO connection inside an application transaction hides cache and lock writes until commit. Documented in README.

## Verification

- `composer validate --strict`, PHP lint, `composer audit --locked` (no advisories), PHPStan maximum (no errors), `composer demo`, `composer demo-lock`, Windows junction smoke, benchmark smoke: passed locally on Windows, PHP 8.5.13.
- PHPUnit: **42 tests, 165 assertions** (was 31/125), all passing locally. The `mysql` and `redis` groups were not run locally (no Redis extension or server; no database was created); MySQL semantics were reproduced and re-verified on the local MariaDB 10.4 with session-only `TEMPORARY` tables.
- Code Audit `scan --changed`: 20 files, 0 findings. `git-meta --range origin/main..HEAD`: 0 findings.
- CI run [`50815432697`](https://github.com/gouveatech/cache/actions/runs/50815432697) on `efb35bc`: **11/11 jobs passed**, including PHP 8.1–8.5 on Ubuntu and Windows and the real MySQL 8.4 / Redis 7.4 integration job.

## Final state

Functional SHA of this audit: `efb35bc` (fixes). This report is committed afterwards as documentation only. Nothing was tagged, released or published.
