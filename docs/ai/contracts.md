# Contracts

- `CachePool` implements `Psr\Cache\CacheItemPoolInterface`.
- `CacheItem` implements `Psr\Cache\CacheItemInterface` and the package's optional `TaggableCacheItemInterface`.
- `Psr16Cache` implements `Psr\SimpleCache\CacheInterface`.
- `Psr16Cache::setMultiple()` converts PHP integer map keys to decimal strings because PHP coerces numeric-string array keys; returned multiple-read iterables preserve numeric-string keys.
- `CacheStoreInterface` is a byte-oriented driver contract with explicit `DriverCapabilities`.
- `LockBackendInterface` implements atomic owner-based lease operations and exposes `LockCapabilities`.
- `CacheNamespace::tenant()` isolates a tenant namespace but does not authenticate the tenant.
- Null, false, zero, binary strings, arrays, and serializable objects must retain their types on round-trip when used with a codec that supports them.
- Invalid keys throw `InvalidCacheKeyException`, which implements both PSR invalid-argument interfaces.
