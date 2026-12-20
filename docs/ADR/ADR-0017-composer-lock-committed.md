# ADR-0017: Commit composer.lock for reproducible CI/deployments

- Status: ACCEPTED (2026-12-20 — external-review backlog item ERN-9, P2)
- Supersedes the interim policy recorded in CONVENTIONS.md on 2026-12-20 ("lock intentionally uncommitted")

## Context

The external audit (docs/external/GITHUB-PRD-CODE-COMPARISON.md, P2-2) flagged that the repo carried
no `composer.lock`, so the exact resolved dependency set of every CI run and deployment was not
byte-reproducible from the repository. The interim policy relied on `^` constraints resolving
consistently (`codeigniter4/framework ^4.7` resolved to 4.7.7 in every observed run), which is
observation, not reproducibility: an upstream patch release could silently shift the resolved set
between two deployments.

The local offline lane (ADR-0016 posture: the suite is executed in the authoring sandbox) has
maintained a full `composer.lock` since the first `composer install`; it is the exact lock CI has
implicitly been verifying (910/910 and the ERN-3 gate chain runs all executed against this
resolution).

## Decision

**Commit `composer.lock` to the repository.** The lock generated in the offline lane (PHP 8.4.28,
`codeigniter4/framework` 4.7.7, Shield/Queue/Tasks/Settings pinned, `phpunit/phpunit` 10.5.x) becomes
the committed authority:

- CI `composer install` now installs the EXACT locked set — dependency drift can no longer change
  CI results between runs.
- Deployments install the same set the tests verified.
- The ADR-0014 install gate (`php spark list`) stays as the first-boot verification.

## Consequences / trade-offs

- Dependency updates now require a deliberate `composer update` + lock-refresh commit — the change
  becomes visible in review instead of happening implicitly at install time.
- The lock pins a platform requirement of PHP `^8.4` (composer.json constraint); future PHP version
  bumps must refresh the lock (documented in CONVENTIONS).
- `vendor/` stays untracked; the lock is the only reproducibility artifact.
- Rollback: reverting this ADR means removing the file and restoring the interim CONVENTIONS text;
  no code depends on the lock being present.

## Evidence

- Local lane: `composer validate` — composer.json valid, lock in sync; suite 929/929 green against
  this exact lock (2026-12-20).
- CI: the same lock now installs on the CI runner (run recorded in PROGRESS at push time).
