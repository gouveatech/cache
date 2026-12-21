# Threat model

## Assets

- Tenant and application separation in cache keys.
- Integrity of cache values and lock ownership.
- Availability and bounded resource use of cache operations.
- Storage credentials and local filesystem boundaries.

## Trust boundaries

- The application authenticates a tenant and passes that tenant identifier to `CacheNamespace`.
- The configured cache service or directory is operated as trusted infrastructure.
- Optional Core integration receives its store and codec from an explicit application factory.
- `AuthenticatedPhpCodec` trusts holders of its HMAC key. All readers must have the same key.

## Attacks addressed

- User key and tenant strings cannot become paths, SQL identifiers, or Redis command fragments.
- Cache payloads are size bounded by codec/store configuration; arrays have depth and entry bounds.
- Malformed or undecodable values are misses. Object deserialization is available only through the HMAC-checking codec.
- File paths are canonicalized, directories are checked against the root, symlink entry and lock paths are rejected, and writes use temporary files plus rename under process locks.
- PDO binds data values and restricts table prefixes to a small identifier grammar.
- Redis uses fixed scripts and hashed keys; no database flush operation is exposed.
- Lock release and renewal require the matching owner token. Expired owners cannot release a newer owner’s lease.
- Array driver entries, deferred saves, version metadata, and locks have explicit capacity limits.

## Out of scope / residual limits

- A namespace does not authorize access; application middleware must establish trusted tenant context.
- `SafeValueCodec` is not a MAC and does not protect against an attacker able to forge storage bytes.
- HMAC authentication does not encrypt data and does not protect a key compromised at runtime. It also does not bind a value to its cache key, namespace, tenant, expiry, or tags, so entries written by a party with storage access can be replayed across keys or tenants.
- Version counters (namespace and tag invalidation) must survive for as long as entries they invalidate can be read. A Redis `allkeys-*` eviction policy can drop a counter; use `noeviction` or `volatile-*`.
- Lock names are global to a backend. Callers that serve several tenants must include the trusted tenant identifier in the lock name or use a separate backend per tenant.
- File path checks cannot prevent a hostile process with write access to the same directory from racing filesystem operations. Use an owned private root and validated local filesystem.
- Leases can expire during pauses and partitions; this package has no fencing sequence. Old work must be made idempotent or checked transactionally by the consumer.
- Database, Redis, and disk total capacity is deployment-managed; per-entry limits do not replace service quotas and retention monitoring.
- No claim is made for network filesystems, cross-region clocks, or exactly-once execution.
