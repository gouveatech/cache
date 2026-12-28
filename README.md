# GouveaTech Cache

PSR-6 and PSR-16 cache adapters, explicit storage drivers, and atomic lease locks for PHP 8.1–8.5. The package has no required framework or server dependency; PDO, PhpRedis, and GouveaTech Core integrations are optional.

## Install

Version **v0.1.0** is published on [Packagist](https://packagist.org/packages/gouveatech/cache) and as a [GitHub release](https://github.com/gouveatech/cache/releases/tag/v0.1.0). Install it with:

```sh
composer require gouveatech/cache:^0.1.0
```

Composer installs the official `psr/cache` and `psr/simple-cache` contracts. No framework bootstrap is required.

## Basic use

```php
use GouveaTech\Cache\CachePool;
use GouveaTech\Cache\Codec\SafeValueCodec;
use GouveaTech\Cache\Psr16Cache;
use GouveaTech\Cache\Store\ArrayStore;

$pool = new CachePool(new ArrayStore(), new SafeValueCodec());
$cache = new Psr16Cache($pool);
$cache->set('catalog.version', 42, 300);
$version = $cache->get('catalog.version');
```

`ArrayStore` is bounded and process local. It is suitable for tests and single-process use; it does not share entries or locks between PHP workers.

## Drivers

| Driver | Construction | Process/host scope |
| --- | --- | --- |
| Array | `new ArrayStore()` | Current PHP process only; bounded entry and byte capacity |
| File | `new FileStore($privateDirectory)` | Processes on one local filesystem; not a multi-host lock service |
| PDO | `new PdoStore($pdo)` | SQLite coordinates processes using the same file; MySQL can coordinate hosts |
| Redis | `new RedisStore($redis, 'app:cache:')` | Shared Redis service; requires a compatible PhpRedis client |

PDO accepts SQLite and MySQL and creates two prefixed tables by default. Use a connection that is not inside an application transaction for cache and lock writes: an open transaction keeps them invisible to other processes until it commits. Set `initializeSchema: false` and call `createSchema()` through an approved deployment procedure when runtime DDL is not appropriate. Values are bound parameters; table prefixes are validated identifiers. PostgreSQL is not supported by this candidate.

Redis requires a client object implementing the PhpRedis `get`, `set`, `del`, `incr`, and `eval` methods. The package does not connect to or configure Redis implicitly. It never flushes a database or server. Use a unique prefix per application and environment. Version counters have no expiry: run Redis with a `noeviction` or `volatile-*` policy (never `allkeys-*`) so a counter is not evicted while entries that depend on it can still be read.

All drivers expose immutable `DriverCapabilities`. Lock backends expose `LockCapabilities`; use these flags instead of assuming a local driver coordinates across hosts. Stores default to a 2 MiB limit for the complete cache envelope, which leaves room for the default 1 MiB encoded value plus its metadata. Entry payload limits are configurable. Persistent store capacity and retention should also be bounded by the deployment's filesystem, database, or Redis quota.

The file store uses 256 lock shards for entries and 256 for version metadata. Operations whose hashes share a shard serialize briefly, keeping lock-file count bounded while retaining process-safe access.

## Values and trust boundary

`SafeValueCodec` encodes scalar values, binary strings, and bounded acyclic arrays without hydrating PHP objects. It rejects values outside its configured depth, entry, and byte limits. Its format is not encrypted or authenticated; the storage location must be protected from writers that can forge entries. A deferred item is returned by `getItem()` and `hasItem()` as a hit until it expires, and pending deferred items are committed when a pool is released; call `commit()` when the outcome matters.

PSR-6 and PSR-16 require lossless round trips for serializable PHP objects as well as scalar and array values. For trusted application cache storage, configure `AuthenticatedPhpCodec` with an application-held key of at least 32 bytes. It verifies an HMAC before allowing PHP object deserialization. Every process that reads the same entries must use the same key. This authenticates stored bytes but does not encrypt them. Do not use it when an attacker can write entries or learn the key.

```php
use GouveaTech\Cache\CachePool;
use GouveaTech\Cache\Codec\AuthenticatedPhpCodec;
use GouveaTech\Cache\Store\PdoStore;

$key = getenv('CACHE_AUTHENTICATION_KEY');
if (!is_string($key) || strlen($key) < 32) {
    throw new RuntimeException('Cache authentication key is not configured.');
}
$pool = new CachePool(new PdoStore($pdo), new AuthenticatedPhpCodec($key));
```

The key is configuration, not cache data. Rotate it deliberately: existing authenticated entries become misses after a key change unless the application supplies an explicit multi-key migration codec.

## TTL, namespaces, and tags

TTL is measured in whole seconds. A null TTL means no requested expiration. Zero and negative TTLs delete or immediately expire the entry. `CacheNamespace::tenant()` encodes the application and tenant identifiers before hashing storage keys:

```php
use GouveaTech\Cache\CacheNamespace;
use GouveaTech\Cache\TaggableCacheItemInterface;

$tenantPool = $pool->withNamespace(CacheNamespace::tenant($trustedTenantId, 'billing'));
$item = $tenantPool->getItem('invoice-summary');
if (!$item instanceof TaggableCacheItemInterface) {
    throw new LogicException('This pool does not return taggable items.');
}
$tenantPool->save($item->set($summary)->expiresAfter(60)->tag('invoice'));
$tenantPool->invalidateTag('invoice');
```

`getItem()` declares the PSR-6 `CacheItemInterface` return type, so narrow the item to `TaggableCacheItemInterface` before calling `tag()`; static analysers reject the call otherwise. Items returned by `CachePool` always implement it.

The caller must derive `$trustedTenantId` from authenticated request or work-unit context. A namespace separates keys; it does not authorize tenant access. Tag invalidation is logical and atomic through version counters; removed payloads may remain physically present until expiry or backend cleanup. Version metadata must be retained for as long as entries may remain valid.

## Locks

```php
use GouveaTech\Cache\Lock\LockManager;
use GouveaTech\Cache\Lock\PdoLockBackend;

$manager = new LockManager(new PdoLockBackend($pdo));
$lease = $manager->acquire('scheduler:daily-close', waitSeconds: 0.2, leaseSeconds: 30);
if ($lease !== null) {
    try {
        runDailyClose();
    } finally {
        $lease->release();
    }
}
```

Acquisition, renewal, and release compare the owner token atomically in PDO and Redis. File locks use `flock` guards and atomic lease-file replacement between processes on a local filesystem. `ArrayLockBackend` is process local. A lease can expire while its holder is paused or partitioned; the old holder may continue running after another process acquires the lease. The lock does not provide fencing tokens and cannot by itself make external side effects exactly once. Use transaction-level checks, idempotency, or a fencing sequence when stale work could mutate shared state.

Lease timestamps use the injected clock at millisecond precision, so a lease lasts the number of seconds requested. Distributed hosts need sufficiently synchronized clocks. Redis expiration itself is server-managed after the client supplies the remaining TTL.

For a positive `waitSeconds`, retries stop at the deadline and a late successful acquisition is released before returning. A zero timeout performs one immediate backend attempt. PHP cannot interrupt an in-flight synchronous backend call, so PDO lock wait settings, Redis client timeouts, and local filesystem behavior still determine the maximum duration of a blocked call.

## Optional Core integration

`GouveaTech\Cache\Integration\Core\CacheServiceProvider` implements the published Core provider contract. It is loaded only by applications that install `gouveatech/core`. Pass an explicit `Container`-aware factory that creates the correct store, codec, namespace, and clock for each Core execution scope. The provider binds `CachePool` and `Psr16Cache` as scoped services, avoiding a process-global mutable pool. The standalone package does not require Core, Multitenant, DataLayer, or Persistence.

## Run locally

```sh
composer validate --strict
composer lint
composer test
composer analyse
composer audit --locked
composer demo
composer demo-lock
composer benchmark
```

The integration PHPUnit configuration uses real MySQL and Redis services:

```sh
vendor/bin/phpunit --configuration phpunit.integration.xml.dist
```

See [architecture](ARCHITECTURE.md), [security](SECURITY.md), and [threat model](THREAT-MODEL.md) for operational boundaries.

## License

Version 0.2.0 is source-available under the MIT License, Commons Clause 1.0 and GouveaTech Commercial Integration and Attribution Addendum 1.0. It permits free use, study, modification, redistribution and integration into commercial software and paid SaaS products with substantial independent functionality, including where the package contributes substantially to product value. Selling or hosting the Software itself, or a substantially equivalent renamed or mechanically modified package, remains restricted. Preserve original notices and identify authorship accurately. The published v0.1.0 release remains under its original terms. This is not an OSI-approved Open Source license. See [LICENSE](LICENSE).
