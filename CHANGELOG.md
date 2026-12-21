# Changelog

## 0.1.0 - 2026-12-21

- First stable release of the PSR-6 and PSR-16 cache pools, cache stores, and lease locks.
- Includes bounded array and file stores, PDO SQLite/MySQL and optional PhpRedis drivers; process-local, file, PDO and Redis lock backends; tenant namespaces; tag invalidation; injectable clocks; bounded codecs; and optional scoped Core integration.
- Includes the ten independently audited corrections: deferred-item hit/expiry semantics and pool-release persistence; replacement metadata handling; codec depth enforcement; millisecond lease timing; idempotent and byte-exact MySQL lock checks; checked PDO statement results; and Redis oversized-entry and long-TTL handling.
- Supports PHP >=8.1 <8.6. Runtime dependencies are `psr/cache` ^3.0 and `psr/simple-cache` ^3.0. PDO, PhpRedis and GouveaTech Core integrations remain optional.
