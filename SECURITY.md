# Security policy

## Supported versions

Security reports for the current supported release line are accepted through GitHub Security Advisories at <https://github.com/gouveatech/cache/security/advisories/new>.

## Storage and serialization

- Protect cache directories, database accounts, Redis ACLs, and prefixes from untrusted writers.
- `SafeValueCodec` never hydrates objects, but does not authenticate or encrypt cache entries.
- `AuthenticatedPhpCodec` checks HMAC before `unserialize()` and requires an application-held secret. It is not encryption. Do not share the key with untrusted workers. The MAC covers the serialized value only: it is not bound to the cache key, namespace, tenant, expiry, or tags, so a writer to the storage can replay a genuine entry under another key or tenant. Treat the storage as a trusted boundary even with this codec.
- The package does not log values, keys, serialized payloads, connection strings, or credential material.
- Cache entries and version metadata use fixed internal hashes; user keys are not interpolated into SQL or Redis scripts.

## Files and locks

Use a private local directory with permissions established by the deployment owner. The file driver rejects configured roots and child directories that resolve through symlinks, serializes local file access with `flock`, and writes records through same-directory temporary files followed by rename. PHP path checks cannot eliminate races against a hostile process that can concurrently replace paths under the same writable root. Such a process is inside the storage trust boundary.

File locks coordinate processes only where the filesystem implements compatible `flock` and rename semantics. They are not advertised as multi-host locks. Do not place this backend on an unvalidated network filesystem.

## Distributed leases

PDO and Redis compare owner tokens for atomic acquire, renew, and release. A lease is not a fencing token: a paused former owner may continue work after expiry. Add application-level idempotency, transactional validation, or fencing where that risk matters. Infrastructure failures throw a cache/lock exception; they never return a successful lease.

## Reporting

Include the affected version, driver, minimal synthetic reproduction, and expected versus actual behavior. Do not include production cache values, credentials, tokens, tenant data, or serialized payloads.
