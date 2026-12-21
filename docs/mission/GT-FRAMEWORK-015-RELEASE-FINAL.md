# GT-FRAMEWORK-015-RELEASE-FINAL

> **Retomada**
> - Done and evidenced: annotated tag, stable GitHub Release, and Packagist `v0.1.0`; Packagist source/dist both match `7d13a0944d9b93f47a4311fe233a2811e1ac703a`.
> - Public consumer: stable Packagist ZIP, Core, strict Composer, online audit, integration checks, and distributed examples passed.
> - Quality: CI `50855394170` passed 11/11; release workflow `50856776145` succeeded using repository `GITHUB_TOKEN`.
> - Next: commit/push the final report and official inventory update, confirm their CI, and release governance.

## Current status

The stable annotated tag is unchanged. The public stable release is [Cache v0.1.0](https://github.com/gouveatech/cache/releases/tag/v0.1.0), published on 2026-12-21. GitHub reports `draft=false` and `prerelease=false`. Its annotated tag object `aa14cb79c6d37f4691915f9910d718c084f4fa9a` targets the approved release-preparation commit `7d13a0944d9b93f47a4311fe233a2811e1ac703a`.

The manual release workflow [run 50856776145](https://github.com/gouveatech/cache/actions/runs/50856776145) completed successfully. It verified the existing annotated tag and exact target SHA, built and inspected the 46-entry Composer archive, then created the stable release with the repository `GITHUB_TOKEN` and `contents: write`. The tag was not moved.

Packagist now indexes stable `v0.1.0`: [gouveatech/cache](https://packagist.org/packages/gouveatech/cache). A new consumer was resolved only through the default Packagist repository, with an isolated Composer home and no custom repositories or development stability.

## Candidate and tag

- Audited functional SHA: `efb35bc20bf4ccce93a9c04a8483a258e7adfcce`.
- Release-preparation commit and tag target: `7d13a0944d9b93f47a4311fe233a2811e1ac703a`. Changes after the functional SHA are release documentation and distribution exclusions.
- Annotated tag: `v0.1.0`.
- Public annotated tag object: `aa14cb79c6d37f4691915f9910d718c084f4fa9a`, pointing to the release-preparation commit. Tagger identity is Angelo Gouvea with the authorized GitHub noreply address.
- The public tag ref and annotated tag object were independently read from the GitHub API. The tag is unsigned, consistent with the repository's existing tag practice.

## Distribution and consumer validation

The first Composer archive included development caches and reservation metadata. `.gitattributes` was corrected before tagging. The resulting local release archive was 44,369 bytes with 46 entries; runtime files remained present, while vendor, runtime caches, test files, and governance metadata were excluded. The installed public GitHub tag ZIP likewise contained the runtime and examples without vendor, `var`, or `.gt-agentes` entries.

The earlier GitHub tag ZIP consumer remains recorded as a separate distribution check. The final Packagist consumer ran `composer require gouveatech/cache:0.1.0 --prefer-dist`; it resolved stable `v0.1.0`. `composer.lock` records `source.reference` and `dist.reference` as `7d13a0944d9b93f47a4311fe233a2811e1ac703a`; `dist.type` is `zip`, from the GitHub API ZIP URL. Stable Core `v0.1.0` and stable PSR dependencies also came from Packagist.

Results:

- `composer validate --strict`: passed.
- `composer audit --locked`: online, no advisories.
- Final strict validation and audit were run with official Composer 2.11.4 in a temporary PHAR. Its SHA-256 matched the published value; the global Composer installation was not changed.
- Installed Cache version and autoload: stable `v0.1.0`, PSR-4 `GouveaTech\Cache\` loaded.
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
- CI run [50855394170](https://github.com/gouveatech/cache/actions/runs/50855394170): 11/11 jobs passed on commit `28ffdf0c506fd6ac4036e2ff8a0eafda587106df`.
- Release workflow [50856776145](https://github.com/gouveatech/cache/actions/runs/50856776145): completed successfully, including the annotated tag and distribution checks.
- The ten independently identified defects and their regressions are detailed in [GT-FRAMEWORK-015-AUDIT.md](GT-FRAMEWORK-015-AUDIT.md); the release candidate remains at the approved functional SHA.

## Security limits

The approved audit documents these legitimate limits: the HMAC codec authenticates serialized data but does not encrypt it and is not bound to tenant/key/expiry metadata; locks do not provide fencing tokens; Redis version counters must not be evicted; lock names are global to a backend and tenant-aware callers must include the trusted tenant in the name; storage retention and capacity are deployment-managed. These are not represented as guarantees by this release.

## Official inventory

The root catalog was updated in section 14 at `C:/xampp/htdocs/gouveatech/docs/inventario/CATALOGO-APLICATIVOS-GOUVEATECH.md` to record the Packagist source/dist references, GitHub Release, CI, and consumer result. The scoped inventory commit is `b9dee21` (`docs(inventory): record Cache v0.1.0 publication`).

## Final status

**APROVADO, PUBLICADO E HOMOLOGADO.** The existing tag, GitHub Release, Packagist ZIP installation, stable dependencies, functional consumer checks, online Composer audit, CI, and official inventory entry are verified. Remaining work is limited to committing/pushing this report and inventory entry, confirming the resulting CI, and releasing the governance reservations.

