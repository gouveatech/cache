# Architecture

The package has four layers:

1. **PSR adapters** — `CachePool` implements PSR-6; `Psr16Cache` adapts the same pool to PSR-16.
2. **Typed value codecs** — `ValueCodecInterface` separates storage bytes from PHP values. The safe codec avoids object hydration; the authenticated codec supports full PHP serialization only after HMAC verification.
3. **Byte stores** — `CacheStoreInterface` defines read, write, conditional delete, version read, and atomic version increment. Array, file, PDO, and PhpRedis backends implement it without changing the PSR adapters.
4. **Lease locks** — `LockBackendInterface` exposes atomic acquire, renew, and owner-checked release. `LockManager` bounds names, retry wait, and lease duration and generates random owner identifiers. It cannot interrupt a synchronous backend call; consumers must also configure PDO, Redis, and operating-system timeouts.

## Isolation

`CacheNamespace` stores names as encoded segments. Item, namespace version, and tag version keys are derived from a namespace plus the application key using SHA-256. Tenant namespaces are caller supplied and must come from trusted context. Pools contain only per-instance deferred items; no static or process-global cache state is used.

The optional Core provider binds pools and adapters at scoped lifetime. Applications choose the store, codec, namespace, and clock through a factory. No Core, Multitenant, DataLayer, or Persistence class is loaded by the standalone runtime path.

## Expiration and invalidation

Expiry timestamps are evaluated by the injected clock and passed to stores. Pool reads check the envelope expiry as a defense in depth. Tag and namespace invalidation increment atomic version records instead of scanning every stored key. This provides logical invalidation without a global flush; stale payload bytes can remain until backend expiry or maintenance.

## Failure behavior

Invalid keys throw an exception implementing both PSR invalid-argument contracts. Store failures use a sanitized `CacheException`; corrupted payloads become cache misses and are conditionally deleted where the backend supports compare-and-delete. Lock backend errors throw and never become a successful acquisition.

## Driver scope

- Array entries and locks are local to one PHP process.
- File data and locks can be shared by processes on a validated local filesystem.
- SQLite is local database storage and does not claim multi-host capability.
- MySQL and Redis can coordinate across application hosts using the same service and compatible configuration.

No backend promises fencing, exactly-once side effects, or protection against an operator who can modify both the cache data and the HMAC key.
