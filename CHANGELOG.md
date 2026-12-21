# Changelog

## Unreleased

- Audit GT-FRAMEWORK-015-AUDIT corrections: deferred items are hits until expiry and are committed when a pool is released; replacing a value no longer inherits the old value's tags or expiry; `SafeValueCodec` honours its configured depth; `AuthenticatedPhpCodec` refuses values deeper than it can read; leases use millisecond clock precision; MySQL lock renewal, owner identity and payload comparison are byte-exact; PDO statements that fail without an exception are reported; Redis treats oversized foreign entries as misses and caps unbounded TTLs.
- Initial candidate implementation of PSR-6 and PSR-16 cache pools.
- Added array, atomic local-file, PDO SQLite/MySQL, and optional PhpRedis stores.
- Added process-local, file, PDO, and Redis lock backends with explicit capabilities.
- Added tenant namespaces, tag invalidation, injectable clocks, bounded codecs, and an optional scoped Core provider.
