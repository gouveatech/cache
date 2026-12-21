# GT-FRAMEWORK-015-RELEASE-FINAL

> **Retomada**
> - Done and evidenced: annotated `v0.1.0` points to `7d13a0944d9b93f47a4311fe233a2811e1ac703a`; public tag ZIP installed in an isolated Composer consumer.
> - Validation: 42 PHPUnit tests / 165 assertions, Composer strict and audit, PHPStan maximum, lint, examples, and CI 11/11 passed.
> - Pending: GitHub Release creation and report push await renewed Git Credential Manager authentication; Packagist registration was not attempted.
> - Next: create and verify the GitHub Release, finalize this report, push it, verify final CI, and release governance.

## Current status

The stable annotated Git tag exists and is public. The GitHub Release has not yet been created because the configured Git Credential Manager did not provide a credential without interactive authentication. The owner is renewing that authentication. No credential or authentication code was read into this report.

Packagist registration was not attempted, as required by this mission. The package was not found on Packagist during the earlier availability check. Public ZIP homologation below therefore used the GitHub tag archive as a Composer `package` repository, not as a Packagist installation.

## Candidate and tag

- Audited functional SHA: `efb35bc20bf4ccce93a9c04a8483a258e7adfcce`.
- Release-preparation commit and tag target: `7d13a0944d9b93f47a4311fe233a2811e1ac703a`. Changes after the functional SHA are release documentation and distribution exclusions.
- Annotated tag: `v0.1.0`.
- Public annotated tag object: `aa14cb79c6d37f4691915f9910d718c084f4fa9a`, pointing to the release-preparation commit. Tagger identity is Angelo Gouvea with the authorized GitHub noreply address.
- The public tag ref and annotated tag object were independently read from the GitHub API. The tag is unsigned, consistent with the repository's existing tag practice.

## Distribution and consumer validation

The first Composer archive included development caches and reservation metadata. `.gitattributes` was corrected before tagging. The resulting local release archive was 44,369 bytes with 46 entries; runtime files remained present, while vendor, runtime caches, test files, and governance metadata were excluded. The installed public GitHub tag ZIP likewise contained the runtime and examples without vendor, `var`, or `.gt-agentes` entries.

An isolated Composer consumer installed stable Cache `0.1.0` from `https://github.com/gouveatech/cache/archive/refs/tags/v0.1.0.zip`. Its lock entry is ZIP dist at the tag URL with reference `7d13a0944d9b93f47a4311fe233a2811e1ac703a` and no source checkout. Stable Core `v0.1.0` and stable PSR dependencies resolved from Packagist. The consumer had no `path` or VCS repository.

Results:

- `composer validate --strict`: passed.
- `composer audit --locked`: no advisories.
- Installed Cache version and autoload: `0.1.0`, PSR-4 `GouveaTech\Cache\` loaded.
- Functional consumer harness: passed PSR-6 and PSR-16 behavior, falsy values, zero TTL, tag invalidation, Array/File/PDO SQLite stores, Array/File/PDO locks, two tenant namespaces, tenant-scoped tag invalidation, and scoped Core provider bindings across work units.
- Distributed `examples/basic.php` and `examples/locks.php`: both executed successfully from the installed package.

## Quality and audit evidence

- PHPUnit: 42 tests and 165 assertions passed locally on Windows with PHP 8.5.13.
- PHP lint, maximum PHPStan, Composer strict validation, Composer audit, `composer demo`, and `composer demo-lock`: passed.
- Code Audit scan: zero findings. `git-meta` over the release-preparation range: zero findings.
- CI run [50844312132](https://github.com/gouveatech/cache/actions/runs/50844312132): 11/11 jobs passed for PHP 8.1–8.5 on Ubuntu and Windows, including real MySQL 8.4 and Redis 7.4 integration.
- The ten independently identified defects and their regressions are detailed in [GT-FRAMEWORK-015-AUDIT.md](GT-FRAMEWORK-015-AUDIT.md); the release candidate remains at the approved functional SHA.

## Security limits

The approved audit documents these legitimate limits: the HMAC codec authenticates serialized data but does not encrypt it and is not bound to tenant/key/expiry metadata; locks do not provide fencing tokens; Redis version counters must not be evicted; lock names are global to a backend and tenant-aware callers must include the trusted tenant in the name; storage retention and capacity are deployment-managed. These are not represented as guarantees by this release.

## Remaining release steps

After the owner completes Git Credential Manager browser authentication:

1. Create the stable GitHub Release for the existing `v0.1.0` tag and verify its public URL and target SHA.
2. Replace this pending-status section with the verified release URL and timestamp.
3. Run Code Audit `scan --changed`, commit this report with the authorized identity, run `git-meta`, and push without force.
4. Verify final CI, a clean synchronized checkout, and release the governance reservation.

