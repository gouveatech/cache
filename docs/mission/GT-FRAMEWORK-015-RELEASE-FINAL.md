# GT-FRAMEWORK-015-RELEASE-FINAL

> **Retomada**
> - Done and evidenced: annotated `v0.1.0` points to `7d13a0944d9b93f47a4311fe233a2811e1ac703a`; public tag ZIP installed in an isolated Composer consumer.
> - Validation: 42 PHPUnit tests / 165 assertions, Composer strict and audit, PHPStan maximum, lint, examples, and CI 11/11 passed.
> - Release workflow: published and active in `ee98afed10eb8f191477bf11a684cc309a4e82c7`; all four workflow/report CI runs passed 11/11.
> - Next: manually dispatch the workflow for `v0.1.0`, verify the release, finalize and push this report, then release governance.

## Current status

The stable annotated Git tag exists and is public. The repository had no release workflow, so this mission prepares a manual workflow limited to the existing `v0.1.0` tag. It checks the annotated tag target against the approved release-preparation SHA, builds and inspects the Composer archive, then creates the stable release using the workflow's repository `GITHUB_TOKEN` with `contents: write`. No local Git Credential Manager credential is read by this workflow.

The workflow was parsed locally and published in commit `ee98afed10eb8f191477bf11a684cc309a4e82c7`. It is active on GitHub. The Composer archive command was run against the current checkout: 46 entries, all required runtime files present, and no development/cache paths. CI run [50852795753](https://github.com/gouveatech/cache/actions/runs/50852795753) passed 11/11 jobs on the workflow commit. CI run [50853567190](https://github.com/gouveatech/cache/actions/runs/50853567190) passed 11/11 jobs on the report commit `e70e757a6d86127bab0068ff8a0eafda587106df`. The manual release workflow has not yet been dispatched, so the GitHub Release does not yet exist.

Packagist registration was not attempted, as required by this mission. The package was not found on Packagist during the earlier availability check. Public ZIP homologation below therefore used the GitHub tag archive as a Composer `package` repository, not as a Packagist installation.

The official catalog at `C:/xampp/htdocs/gouveatech/docs/inventario/CATALOGO-APLICATIVOS-GOUVEATECH.md` was checked and does not currently list `gouveatech/cache`. This mission asks to confirm the inventory status; no separate catalog edit is included here.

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
- CI run [50852795753](https://github.com/gouveatech/cache/actions/runs/50852795753): 11/11 jobs passed on commit `ee98afed10eb8f191477bf11a684cc309a4e82c7`.
- CI run [50853567190](https://github.com/gouveatech/cache/actions/runs/50853567190): 11/11 jobs passed on commit `e70e757a6d86127bab0068ff8a0eafda587106df`.
- CI run [50854112139](https://github.com/gouveatech/cache/actions/runs/50854112139): 11/11 jobs passed on commit `2e180deb0153675ed085e77c9b99d0b5beac3843`.
- CI run [50854741454](https://github.com/gouveatech/cache/actions/runs/50854741454): 11/11 jobs passed on commit `5635be13bcf37444f0d9d09fca6cb73418e5b66e`.
- The ten independently identified defects and their regressions are detailed in [GT-FRAMEWORK-015-AUDIT.md](GT-FRAMEWORK-015-AUDIT.md); the release candidate remains at the approved functional SHA.

## Security limits

The approved audit documents these legitimate limits: the HMAC codec authenticates serialized data but does not encrypt it and is not bound to tenant/key/expiry metadata; locks do not provide fencing tokens; Redis version counters must not be evicted; lock names are global to a backend and tenant-aware callers must include the trusted tenant in the name; storage retention and capacity are deployment-managed. These are not represented as guarantees by this release.

## Remaining release steps

1. Manually dispatch the published workflow on `main` with `v0.1.0`; it must verify the existing annotated tag and distribution before creating the release.
2. Verify the public GitHub Release URL, stable status, and tag target SHA. Update this report with the workflow run and release result.
3. Run Code Audit `scan --changed`, commit the final report with the authorized identity, run `git-meta`, and push without force.
4. Verify final CI and a clean synchronized checkout, then release the governance reservation.

