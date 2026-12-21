# Security boundaries

- Never use a request-provided tenant ID directly; derive it from authenticated context.
- `SafeValueCodec` avoids PHP object hydration, is bounded, and does not authenticate entries.
- `AuthenticatedPhpCodec` checks HMAC before object deserialization; the key must be secret and shared by authorized readers. It is not encryption.
- Configure external storage ACLs, quotas, and retention. The package never runs Redis-wide flush commands.
- File locking is local-filesystem coordination; PDO/Redis errors fail closed.
- Leases have no fencing token. A consumer must prevent stale work from applying external side effects.
