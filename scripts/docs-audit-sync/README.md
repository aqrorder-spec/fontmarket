# Docs Audit Synchronizer (Phase 1 — report-only)

Reads completed GitHub Actions runs for an exact commit SHA, inspects job/step
logs and artifacts, and compares that evidence with the repository's
documentation checklists. **It is an evidence consumer**: it never reruns
PHPUnit, Composer, MySQL, MariaDB, Docker, MinIO, frontend builds, migration
gates or schema tests, never edits documentation and never creates pull
requests (Phase 1). Work order: `docs/audit/DOCS-AUDIT-SYNC/DOCS-AUDIT-SYNC-IMPLEMENTATION.md`.

## Layout

```
sync.py          CLI: resolve-target + collect-and-compare
github_api.py    Read-only Actions API client (paginated, redirect-safe)
logs.py          Log retrieval states + 11-class redaction
artifacts.py     Artifact inventory, ZIP safety, allowlisted-format parsing
git_diff.py      Docs-only classification, code-evidence SHA walk
registry.py      Registry loading/validation (workflow/module/documentation-map)
evidence.py      Provenance records for runs/jobs/steps/logs/artifacts
compare.py       Deterministic checklist comparator (16 rules)
report.py        The nine report files + schema self-validation
parsers/         ci, schema_contract, harness_harn09, phpunit (JUnit), generic
schemas/         actions-evidence-index, docs-update-plan, checklist-report
tests/           14 stdlib unittest modules + fixtures (no network)
```

## Usage (CI)

`.github/workflows/docs-audit-sync.yml` runs, in order: the self-test suite,
`resolve-target`, `collect-and-compare`, then uploads ONLY the sanitized
reports directory as `docs-audit-sync-<short-code-sha>-<run-id>` (14-day
retention). Permissions are `contents: read` + `actions: read` — nothing else.

## Usage (local, read-only)

```
python3 scripts/docs-audit-sync/sync.py resolve-target \
  --event <github-event.json> --repository aqrorder-spec/fontmarket

python3 scripts/docs-audit-sync/sync.py collect-and-compare \
  --repository aqrorder-spec/fontmarket \
  --audit-head-sha <40-hex> --code-evidence-sha <40-hex> \
  --output /tmp/das/reports --read-all-job-logs --download-artifacts \
  --report-only
```

`GH_TOKEN`/`GITHUB_TOKEN` (or `--github-token`) is used only for
`api.github.com`; anonymous works for this public repository. `--report-only`
is mandatory — the tool refuses any write mode.

## Two SHA values

- `audit_head_sha` — the commit whose documentation tree is audited.
- `code_evidence_sha` — the newest ancestor whose non-documentation paths
  changed; the SHA whose Actions runs form the evidence set. For a docs-only
  push these differ and the docs-only CI no-op is never cited as code-test
  evidence.

Docs-only allowlist (identical to the `ci.yml` detector's `case` list):
`docs/**`, `README.md`, `.github/audit/**`. Merge/root/unknown commits are
fail-closed code-carrying.

## Disposition ladder (highest first)

`BLOCKED_COLLECTION` (API failure) → `REGISTRY_INCOMPLETE` (unmapped docs,
registry drift) → `WAITING_FOR_EVIDENCE` (expected workflow still queued /
applicable-but-absent) → `UPDATES_REQUIRED` (any update/owner finding) →
`IN_SYNC`.

A green run means collection and comparison completed — not that modules are
complete, checklists are current, or production verification passed.

## Report artifact contents

`ACTIONS-EVIDENCE-INDEX.json`, `DOCUMENTATION-CHECKLIST-REPORT.md` (11
required sections), `DOCS-UPDATE-PLAN.json`, `DOCS-AUDIT-SUMMARY.md`,
`registry-validation.json`, `changed-paths.txt`, `log-findings.jsonl`,
`artifact-inventory.json`, and `CHECKLIST-RESULTS.json` (the machine-readable
checklist results, validated by `schemas/checklist-report.schema.json`).

## Troubleshooting

- **A source workflow completes but no sync runs** — the sync only triggers on
  the four registered source workflows' `workflow_run` events on `main`
  (push-source). Check the workflow name matches the registry exactly.
- **`resolve-target FAILED: foreign repository / non-push source event** —
  the trust gate rejected a fork/PR/non-push run; this is correct behavior.
- **Disposition `BLOCKED_COLLECTION`** — read
  `ACTIONS-EVIDENCE-INDEX.json → collection_warnings` for the exact API error
  category (rate limit, permission, server); nothing is claimed CURRENT on a
  failed collection.
- **Logs show `state: UNAVAILABLE` with a redirect warning** — the redirect
  target was not a GitHub download host; the token is never forwarded there.
- **`WAITING_FOR_EVIDENCE`** — another expected workflow for the same SHA is
  still running; its completion triggers the final (complete) sync pass.
  Duplicate sync runs are by design; they are idempotent re-collections.

## Extending

Add a workflow: register it in `.github/audit/workflow-registry.json` (name
must match the YAML `name:`, path rules must match its push filters or the
drift check flags `WORKFLOW_PATH_RULE_DRIFT`), add a parser if it carries
structured evidence, and add the workflow to the `workflow_run` trigger list.
Run the suite: `python3 -m unittest discover -s scripts/docs-audit-sync/tests`.
