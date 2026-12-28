# DOCS-AUDIT-SYNC-IMPLEMENTATION.md

**Work order:** DOCS-AUDIT-SYNC — Evidence-Driven Documentation Synchronizer  
**Repository:** `aqrorder-spec/fontmarket`  
**Target branch:** `main`  
**Reference baseline inspected:** `345dc5e0a50df40975115d8f943421b89081cf71` (2026-12-28)  
**Implementation mode:** report-only first; no automatic edits or pull requests in Phase 1  
**Priority:** P1 — CI cost reduction and audit evidence consistency  
**Owner decisions required:** none for report-only implementation; any policy or production decision remains owner-controlled.

---

## 0. Executive mandate

Build a separate **Docs Audit Synchronizer** that reads completed GitHub Actions runs for an exact commit SHA, inspects every relevant job and step log, downloads and parses available evidence artifacts, compares that evidence with the repository's documentation checklists, and produces a deterministic report of documents and sections that are stale or require an owner action.

The synchronizer is an evidence consumer. It must not rerun PHPUnit, Composer, MySQL, MariaDB, Docker, MinIO, frontend builds, migration gates, security suites, or schema tests.

At the same time, make docs-only pushes inexpensive:

1. Keep the existing `CI` workflow and its visible check context, but add a cheap change-detection job.
2. Skip its expensive PHP/MySQL/PHPUnit/Security/Frontend job when the commit changes only documentation and audit registry files.
3. Restrict the HARN-09 push trigger to harness-relevant paths; retain manual `workflow_dispatch`.
4. Keep the existing Schema Contract Matrix path filters; do not widen them.
5. Trigger the synchronizer after relevant source workflows complete. It reads their results; it does not execute them again.

The intended separation is:

```text
Source commit
  ├─ code change ──> Engineering CI / Schema Matrix / HARN workflow (as applicable)
  │                     └─ completed Actions evidence + artifacts
  │                                      │
  │                                      v
  │                           DOCS-AUDIT-SYNC
  │                                      │
  │                    logs + artifacts + Git diff + registries
  │                                      │
  │                                      v
  │                         documentation comparison
  │                                      │
  │                                      v
  │                         reports + update plan
  │
  └─ docs-only change ──> CI change detector (cheap)
                           └─ expensive engineering job skipped
                                      │
                                      v
                             DOCS-AUDIT-SYNC
                               compares against
                         latest valid code-carrying evidence
```

**A green Docs Audit Synchronizer run means collection and comparison completed. It does not mean every module is complete, every checklist is current, or production verification passed.**

## 1. Baseline and repository facts

The work order is grounded in the repository state observed at the reference baseline.

| Item | Observed baseline | Required treatment |
|---|---|---|
| `main` | `345dc5e0a50df40975115d8f943421b89081cf71` | Re-read HEAD before implementation; never assume this SHA remains current. |
| `.github/workflows/ci.yml` | `CI`, push to `main` and pull requests; one PHP 8.4 / CI4 4.7 matrix job with Composer, MySQL 8.4 migration gates, PHPUnit, Security, MySQL concurrency, Composer audit, frontend build. | Add docs-only change detection; preserve full suite for code changes. |
| `.github/workflows/harness-harn09.yml` | `Harness HARN-09 (MinIO healthcheck proof)`, push to `main` plus manual dispatch. | Add a push path filter for harness/runtime-relevant paths; retain manual dispatch. |
| `.github/workflows/schema-contract-matrix.yml` | `Schema Contract Matrix`; already has path filters for migrations, repositories, application queries, migration gate command, database scripts, workflow, Composer files. | Preserve and include in source workflow registry. |
| HARN-09 runtime | Registry access has been denied in recent evidence; live matrix is recorded `BLOCKED`, not passed. | Never translate workflow/job success or skipped live proof into runtime success. |
| HARN-11 T06 | Classifier/failure fixtures recorded FIXED-CI / agent-side complete; HARN-09 runtime remains OPEN / owner-blocked. | Preserve distinction between classifier CI evidence and real MinIO proof. |
| Audit 28-domain inventory | `docs/audit/MODULE-28-MASTER-INVENTORY.md`; 18 module roots and 10 domains without standalone roots at the inventory snapshot. | Use as current source-of-truth module inventory until a newer audited inventory replaces it. |
| Wave A reconciliation | Latest commit message records the 28-module documentation reconciliation and ledger updates. | Synchronizer must keep historical evidence and mark superseded claims; never silently rewrite history. |

### 1.1 Known audit pack paths

The following paths were directly observed or explicitly referenced by the current audit index/inventory and must be seeded into the documentation registry:

```text
docs/audit/README.md
docs/audit/MODULE-28-MASTER-INVENTORY.md
docs/audit/MODULE-COMPLETION-MATRIX.md
docs/audit/MODULE-FLOW-ACCEPTANCE.csv
docs/audit/MODULE-CREDENTIAL-REGISTER.md
docs/audit/MODULE-RELEASE-GATES.md
docs/audit/OWNER-VERIFICATION-CHECKLIST.md
docs/audit/implementation/README.md
docs/audit/implementation/IMPLEMENTATION-LEVEL-AUDIT.md
docs/audit/implementation/MODULE-EVIDENCE.csv
docs/audit/flow/FLOW-TEST-MATRIX.csv
docs/audit/handoff/SECURITY-HARNESS.md
docs/audit/HARNESS/HARNESS-AUDIT.md
docs/audit/HARNESS/HARN-11-RESIDUAL-REMEDIATION-H11-T06.md
docs/audit/ASSET-S3/ASSET-S3-AUDIT.md
```

The first implementation task must also inventory **all currently tracked files** under `docs/audit/**`, `docs/plans/**`, and `docs/runbooks/**` with `git ls-files`. Do not assume the list above is exhaustive. Every discovered audit document must either receive an explicit mapping in the registry or be reported as `UNMAPPED_AUDIT_DOCUMENT` until classified.

Other canonical project records that participate in audit consistency:

```text
README.md
docs/PROGRESS.md
docs/MEMORY.md
docs/SDD_LEDGER.md
docs/ROADMAP.md
docs/CHECKPOINTS.md
docs/PRD*.md
docs/ADR/**
docs/runbooks/**
```

`docs/external/**` and `docs/history/**` are historical/reference sources. They may be cited or identified as superseded, but must not be automatically rewritten.

## 2. Objectives and non-objectives

### 2.1 Objectives

- Read all GitHub Actions workflow runs associated with the exact code-evidence SHA, not merely the workflow that triggered the synchronizer.
- Read all jobs and all steps in each relevant run, including skipped, cancelled, failed, timed-out and neutral states.
- Download job logs and inspect all relevant log content; produce sanitized findings, not unredacted raw logs in committed documentation.
- Discover and inspect available workflow artifacts, including JSON, CSV, XML/JUnit, Markdown, text and log evidence.
- Keep run ID, attempt number, workflow ID/name, job ID/name, step number/name, artifact ID/name, head SHA and evidence digest as provenance.
- Compare changed source paths, test paths, CI results, evidence manifests, audit matrices, owner decision registers and production-verification registers.
- Maintain a registry for all 28 target domains and the entire tracked audit pack.
- Generate a clear document update plan with exact file, section/heading, evidence source, mismatch, required action and ownership.
- Work in credentialless mode. The workflow requires GitHub read access only.
- Avoid all test/build/runtime execution in the synchronizer.

### 2.2 Non-objectives

- Do not run or rerun any engineering tests or production verification.
- Do not change application code, migrations, schema, business policies or provider configuration.
- Do not enter, request, print, infer or store production credentials.
- Do not decide legal, tax, FX, commission, payout, refund, licensing, seller, moderation, analytics-consent or operating-mode policies.
- Do not close owner-side, staging or production gaps from CI evidence alone.
- Do not auto-edit audit documents or create pull requests in Phase 1.
- Do not delete, rewrite or purge historical audit records.
- Do not treat a workflow-level `success` as proof that every job/step executed or that runtime gates passed.

## 3. Deliverables and repository layout

Create the following implementation surfaces:

```text
.github/
  audit/
    documentation-map.json       # Audit-pack/document/checklist mapping
    module-registry.json          # 28-domain registry + repository roots + status snapshot
    workflow-registry.json        # Source workflows + path applicability rules
  workflows/
    docs-audit-sync.yml           # New reader/synchronizer workflow

scripts/
  docs-audit-sync/
    README.md                     # Local usage, API contract, troubleshooting
    sync.py                       # CLI and orchestration entry point
    github_api.py                 # Paginated read-only Actions API client
    logs.py                       # Job log retrieval, parsing, redaction
    artifacts.py                  # Artifact inventory/download/safe inspection
    git_diff.py                   # Changed-path and code-evidence SHA resolution
    registry.py                   # Registry validation and path mapping
    evidence.py                   # Evidence normalization and provenance
    compare.py                    # Evidence-to-document checklist comparator
    report.py                     # JSON/Markdown report generation
    parsers/
      ci.py                       # Main CI metrics/parser
      schema_contract.py          # MySQL/MariaDB parity + schema artifacts
      harness_harn09.py           # HARN-09/HARN-10/HARN-11 evidence parser
      phpunit.py                  # JUnit/test-count parser
      generic.py                  # Unknown workflow/step parser (classification only)
    schemas/
      actions-evidence-index.schema.json
      docs-update-plan.schema.json
      checklist-report.schema.json
    tests/
      fixtures/
      test_registry.py
      test_workflow_selection.py
      test_run_pagination.py
      test_job_steps.py
      test_log_redaction.py
      test_artifact_download.py
      test_artifact_zip_safety.py
      test_evidence_provenance.py
      test_docs_only_sha.py
      test_checklist_compare.py
      test_28_module_registry.py
      test_report_statuses.py

```

Generated reports are workflow artifacts only in Phase 1. Do not write generated files back to `main`.

Required output artifact name:

```text
docs-audit-sync-<short-code-sha>-<run-id>
```

Artifact contents:

```text
reports/ACTIONS-EVIDENCE-INDEX.json
reports/DOCUMENTATION-CHECKLIST-REPORT.md
reports/DOCS-UPDATE-PLAN.json
reports/DOCS-AUDIT-SUMMARY.md
reports/registry-validation.json
reports/changed-paths.txt
reports/log-findings.jsonl
reports/artifact-inventory.json
```

Raw downloaded logs and raw provider artifacts must be processed in temporary storage. Do not upload them as-is. Upload only redacted summaries and safe normalized evidence unless a specific artifact is explicitly approved as safe for retention.

## 4. Architecture and processing contract

### 4.1 Two SHA values must be separated

The synchronizer must distinguish:

- `audit_head_sha`: the commit whose documentation/tree is being audited.
- `code_evidence_sha`: the latest ancestor commit whose non-documentation source changed and whose relevant engineering workflows provide evidence.

For a code-carrying push, these can be identical.

For a docs-only push, they usually differ. The synchronizer must compare the new documentation at `audit_head_sha` with the latest valid evidence for `code_evidence_sha`. It must not require a full engineering CI run on the docs-only commit and must not cite the docs-only `CI` no-op as new test evidence.

### 4.2 Workflow-run discovery

For a target `code_evidence_sha`:

1. Query the Actions runs endpoint by exact full SHA:
   `GET /repos/{owner}/{repo}/actions/runs?head_sha={sha}&per_page=100&page={n}`.
2. Follow pagination until no next page remains. Record page count and total run count.
3. Retain all repository Actions workflows found for that SHA, not only the triggering workflow.
4. Match expected workflow runs using `workflow-registry.json` and changed-path applicability.
5. Identify unknown workflows and report them as `UNMAPPED_WORKFLOW`; do not silently discard them.
6. Keep `push`, `workflow_dispatch`, `schedule`, `pull_request`, `merge_group` and other event types distinct. Only trusted `push` runs on `main` are eligible as the default code-evidence baseline. Manual/scheduled runs can be included as supplemental evidence only with their event type explicitly recorded.
7. Verify `head_sha`, `head_branch`, `head_repository.full_name`, `event`, `path`, `run_attempt`, `run_number`, workflow ID and run ID. Never combine evidence from another SHA or fork.
8. When the workflow-run trigger fires before other expected workflows finish, emit `WAITING_FOR_EXPECTED_WORKFLOWS`; a later source-workflow completion will trigger another synchronizer run. Do not sleep for long periods on a runner.
9. When an expected workflow was applicable but no run exists after all source-workflow events complete, record `MISSING_EXPECTED_RUN` and explain which path rule required it.

The `workflow_run` trigger is intentionally configured for all source workflows, so the final completed expected workflow causes a final comparison after the earlier runs are visible. The process is idempotent; duplicate sync runs are acceptable and cheaper than rerunning engineering suites.

### 4.3 Jobs, steps and attempts

For every discovered run:

- Read all jobs using the run's latest attempt endpoint, paginating fully:
  `GET /repos/{owner}/{repo}/actions/runs/{run_id}/attempts/{run_attempt}/jobs?per_page=100&page={n}`.
- Capture each job's `name`, `status`, `conclusion`, `started_at`, `completed_at`, `runner_name` when available, and job ID.
- Capture every step's number, name, status, conclusion, started_at and completed_at.
- Preserve `skipped` separately from `success`. A skipped required runtime matrix is not a pass.
- If a run was rerun, record `run_attempt` and do not merge jobs from an earlier attempt into the latest attempt's conclusion. Previous attempts may be indexed separately as history.
- If an expected step is absent, record `MISSING_STEP`, not PASS.
- If a job or step is `cancelled`, `timed_out`, `failure`, `action_required`, `neutral` or `skipped`, preserve that exact state. Do not normalize every non-success to generic failure.

### 4.4 Logs — read all, retain only safe summaries

For every job in every relevant run, retrieve its complete job log using the Actions job-logs API (or an equivalent GitHub-supported endpoint). Process the returned text in memory/temp storage.

Required behavior:

- Fetch logs for successful, failed, cancelled and skipped jobs where GitHub exposes logs.
- Record a log retrieval state for each job: `READ`, `EMPTY`, `UNAVAILABLE`, `EXPIRED`, `PERMISSION_DENIED`, `NOT_APPLICABLE`.
- Handle temporary redirects without forwarding the GitHub token to an untrusted host. Validate redirect hosts against GitHub's documented download hosts; never attach bearer credentials to arbitrary URLs found in logs.
- Read the full available log, but bound memory and disk usage. Stream large logs, calculate SHA-256, and retain sanitized findings/excerpts only.
- Parse timestamps, step markers, test metrics, test counts, assertions, migration-gate outcomes, schema parity outcomes, artifact-upload outcomes, skip reasons and error signatures where supported.
- Do not interpret arbitrary log text as authoritative status when structured job/step metadata exists. Structured metadata wins; log text provides diagnostic evidence.
- Do not log environment variables, secret values, authorization headers, passwords, JWTs, signed URLs or credential-bearing URL query strings in reports.
- Apply redaction before any excerpt enters JSON/Markdown output. The raw input is never copied into repository files or uploaded as a report artifact.
- Record `log_sha256`, byte count, parser version, redaction count and parser warnings for each job.
- Log content that cannot be classified is `UNCLASSIFIED_LOG_CONTENT`; it remains available only to an authorized human in the GitHub Actions UI.

Minimum redaction patterns include bearer/basic authorization values, common cloud access key shapes, JWTs, URL userinfo, password/token/secret query parameters, private-key blocks, connection strings and values of known GitHub secret names. Redaction is defense-in-depth; the workflow must not intentionally print secrets in the first place.

### 4.5 Artifacts

For every relevant run:

1. List all artifacts and paginate.
2. Record artifact ID, name, size, created/expired timestamps, digest if provided, expiration state and download outcome.
3. Download each unexpired artifact to a temporary directory, subject to the configured size cap.
4. Safely inspect ZIP entries. Reject absolute paths, `..` traversal, symlinks, oversized expansion, excessive file count and suspicious compression ratios.
5. Never execute artifact content or treat embedded scripts as trusted code.
6. Parse allowlisted formats: `.json`, `.jsonl`, `.csv`, `.xml`, `.md`, `.txt`, `.log`, `.sarif` and test result files. Binary files are inventoried only unless a parser explicitly supports them.
7. Capture file path, artifact ID, content SHA-256, parser status and data summary.
8. If an expected artifact is absent, expired or malformed, record the precise state. Never convert unavailable evidence to PASS.
9. Do not upload unredacted artifacts to the synchronizer's output artifact.

Recommended conservative limits for Phase 1 (configurable): 100 MB compressed per artifact, 500 MB expanded per run, 10,000 ZIP entries, 20 MB per text file, and 100 MB total log download per run. Exceeding a limit creates `ARTIFACT_LIMIT_EXCEEDED` or `LOG_LIMIT_EXCEEDED`, never a pass.

### 4.6 Comparison engine

The comparator reads:

- exact Git diff and changed paths;
- Actions workflow/job/step data;
- normalized job logs and artifacts;
- source workflow registry;
- 28-module registry;
- documentation map and checklist rules;
- current Markdown/CSV records at `audit_head_sha`;
- previous valid code-evidence SHA and prior report when available.

Each checklist rule must declare:

- a stable rule ID;
- source evidence class and applicable workflow/job/step/parser;
- module/domain (or `cross-cutting`);
- document target path and heading/CSV field/row key;
- comparison method;
- permitted evidence tier;
- update action;
- whether owner approval is required;
- whether automatic factual refresh is permitted in a later phase.

The comparator must be deterministic and explain every result. No LLM-only inference may mark a checklist satisfied. Heuristic text matches can raise a review finding but cannot close an item.

## 5. Workflow YAML — new Docs Audit Synchronizer

Create `.github/workflows/docs-audit-sync.yml` with the following shape. Adapt syntax only when required by GitHub's current workflow schema; preserve the permissions, trust checks, triggers and report-only behavior.

```yaml
name: Docs Audit Sync

on:
  workflow_run:
    workflows:
      - CI
      - Harness HARN-09 (MinIO healthcheck proof)
      - Schema Contract Matrix
    types: [completed]
    branches: [main]

  workflow_dispatch:
    inputs:
      head_sha:
        description: "Optional exact full commit SHA to audit; defaults to the selected main ref"
        required: false
        type: string

permissions:
  contents: read
  actions: read

jobs:
  docs-audit-sync:
    name: Collect Actions evidence and compare audit documentation
    runs-on: ubuntu-latest
    timeout-minutes: 15

    # The Python trust gate below performs the authoritative validation too.
    # This condition prevents non-main workflow runs from becoming inputs.
    if: >-
      github.event_name == 'workflow_dispatch' ||
      (github.event.workflow_run.head_branch == 'main' &&
       github.event.workflow_run.event == 'push' &&
       github.event.workflow_run.head_repository.full_name == github.repository)

    steps:
      - name: Checkout the exact documentation/evidence commit
        uses: actions/checkout@v4
        with:
          ref: ${{ github.event.workflow_run.head_sha || inputs.head_sha || github.sha }}
          fetch-depth: 0
          persist-credentials: false

      - name: Validate event and resolve exact SHAs
        id: target
        env:
          EVENT_PATH: ${{ github.event_path }}
          DISPATCH_HEAD_SHA: ${{ inputs.head_sha }}
          REPOSITORY: ${{ github.repository }}
        run: |
          set -Eeuo pipefail
          python3 scripts/docs-audit-sync/sync.py resolve-target \
            --event "$EVENT_PATH" \
            --dispatch-head-sha "$DISPATCH_HEAD_SHA" \
            --repository "$REPOSITORY" \
            --output "$GITHUB_OUTPUT"

      - name: Collect all Actions runs, jobs, step logs and artifacts
        env:
          GH_TOKEN: ${{ github.token }}
          GITHUB_REPOSITORY: ${{ github.repository }}
          AUDIT_HEAD_SHA: ${{ steps.target.outputs.audit_head_sha }}
          CODE_EVIDENCE_SHA: ${{ steps.target.outputs.code_evidence_sha }}
          SYNC_OUTPUT: ${{ runner.temp }}/docs-audit-sync
        run: |
          set -Eeuo pipefail
          python3 scripts/docs-audit-sync/sync.py collect-and-compare \
            --repository "$GITHUB_REPOSITORY" \
            --audit-head-sha "$AUDIT_HEAD_SHA" \
            --code-evidence-sha "$CODE_EVIDENCE_SHA" \
            --output "$SYNC_OUTPUT" \
            --read-all-job-logs \
            --download-artifacts \
            --report-only

      - name: Upload sanitized reports only
        if: always()
        uses: actions/upload-artifact@v4
        with:
          name: docs-audit-sync-${{ steps.target.outputs.code_short_sha }}-${{ github.run_id }}
          path: ${{ runner.temp }}/docs-audit-sync/reports/
          if-no-files-found: error
          retention-days: 14
```

### 5.1 Trigger semantics

- `workflow_run` is anchored to the existing `CI` workflow and also listens to HARN-09 and Schema Contract Matrix. Each source workflow completion may invoke the synchronizer; every invocation queries all expected runs for the same exact SHA.
- If another expected workflow is still queued/in progress, record `WAITING_FOR_EXPECTED_WORKFLOWS` and finish without waiting. Its later `workflow_run` completion causes another collection pass.
- The final invocation for that SHA produces the complete report once all applicable expected workflows are terminal.
- Duplicate reports are acceptable and must be deterministic. Do not create an infinite workflow-run loop: `Docs Audit Sync` itself is not listed in its `workflows` trigger.
- Manual dispatch is for backfill/reconciliation only. The selected SHA must belong to this repository and be an ancestor of the current `main` tip unless the operator explicitly enables a separate non-main diagnostic mode.
- Do not trigger from `pull_request` or fork runs. PR code must not be executed in this privileged `workflow_run` context.

### 5.2 No direct `push` trigger in Phase 1

The `CI` workflow remains the cheap anchor for every push. A docs-only push completes the change detector, skips the expensive engineering job, and then triggers Docs Audit Sync through `workflow_run`. This avoids duplicate `push` and `workflow_run` synchronizer runs for the same commit.

## 6. Reduce engineering workflow cost for docs-only commits

### 6.1 `ci.yml` — preserve workflow/check context, skip expensive job

Keep the current `push` and `pull_request` triggers. Add a lightweight `detect-changes` job and gate the existing expensive `tests` job.

Required logic:

- For a pull request, compare `github.event.pull_request.base.sha` with `github.sha`.
- For a push, compare `github.event.before` with `github.sha`.
- If the base SHA is missing/all zero, diff fails, or the file list is unavailable, fail closed to `code_changed=true`.
- Documentation-only allowlist in Phase 1: `docs/**`, root `README.md`, and `.github/audit/**` only.
- Any change to `app/**`, `modules/**`, `tests/**`, `scripts/**`, `deploy/**`, `composer.*`, `package*.json`, `vite.config.*`, `.github/workflows/**`, `phpunit.xml`, `spark`, config, migrations or any unknown path means `code_changed=true`.
- A mixed code+docs commit is a code commit and must run the full engineering job.

Add this job and condition without changing existing test commands:

```yaml
jobs:
  detect-changes:
    name: Detect code vs documentation changes
    runs-on: ubuntu-latest
    outputs:
      code_changed: ${{ steps.diff.outputs.code_changed }}
      docs_only: ${{ steps.diff.outputs.docs_only }}
    steps:
      - uses: actions/checkout@v4
        with:
          fetch-depth: 0
          persist-credentials: false
      - id: diff
        shell: bash
        env:
          EVENT_NAME: ${{ github.event_name }}
          BEFORE_SHA: ${{ github.event.before }}
          PR_BASE_SHA: ${{ github.event.pull_request.base.sha }}
          HEAD_SHA: ${{ github.sha }}
        run: |
          set -Eeuo pipefail
          if [[ "$EVENT_NAME" == "pull_request" ]]; then
            BASE="$PR_BASE_SHA"
          else
            BASE="$BEFORE_SHA"
          fi
          if [[ -z "$BASE" || "$BASE" =~ ^0+$ ]]; then
            echo "code_changed=true" >> "$GITHUB_OUTPUT"
            echo "docs_only=false" >> "$GITHUB_OUTPUT"
            exit 0
          fi
          if ! git diff --name-only "$BASE" "$HEAD_SHA" > "$RUNNER_TEMP/changed-paths.txt"; then
            echo "code_changed=true" >> "$GITHUB_OUTPUT"
            echo "docs_only=false" >> "$GITHUB_OUTPUT"
            exit 0
          fi
          CODE_CHANGED=false
          while IFS= read -r path; do
            [[ -z "$path" ]] && continue
            case "$path" in
              docs/*|README.md|.github/audit/*) ;;
              *) CODE_CHANGED=true; break ;;
            esac
          done < "$RUNNER_TEMP/changed-paths.txt"
          if [[ "$CODE_CHANGED" == "true" ]]; then
            echo "code_changed=true" >> "$GITHUB_OUTPUT"
            echo "docs_only=false" >> "$GITHUB_OUTPUT"
          else
            echo "code_changed=false" >> "$GITHUB_OUTPUT"
            echo "docs_only=true" >> "$GITHUB_OUTPUT"
          fi

  tests:
    needs: detect-changes
    if: needs.detect-changes.outputs.code_changed == 'true'
    # Keep the existing matrix, services, steps and job name unchanged below.
```

The actual implementation must merge `needs` and `if` into the existing `tests` job, not replace or duplicate its matrix. Confirm the repository's required status checks still accept a skipped `tests` job. If branch protection requires an explicit always-run result, add a small summary job with `if: always()`; do not start the expensive test job just to satisfy branch protection.

### 6.2 `harness-harn09.yml` — do not run on docs-only push

The existing HARN-09 workflow currently runs on every `main` push. Restrict only its push trigger to the harness surfaces; keep `workflow_dispatch` intact:

```yaml
on:
  push:
    branches: [main]
    paths:
      - 'deploy/local-harness/**'
      - 'scripts/harness/**'
      - '.github/workflows/harness-harn09.yml'
  workflow_dispatch:
```

If later code changes outside these paths alter the HARN-09 proof contract, add those paths explicitly to this allowlist and to `workflow-registry.json`. Do not use a broad `docs/**` match.

### 6.3 `schema-contract-matrix.yml`

This workflow already uses relevant `paths` filters for migrations, repositories, query paths, migration gate command, database scripts, workflow and Composer manifests. Keep its current filter. Add its exact workflow name and matching path rules to the registry; do not duplicate or broaden the filters merely for Docs Audit Sync.

## 7. Workflow registry

Create `.github/audit/workflow-registry.json`. It is the contract for which source workflows are expected for a given change. Keep `workflow_name` identical to the Actions workflow name, not the filename.

Seed registry:

```json
{
  "schema_version": 1,
  "repository": "aqrorder-spec/fontmarket",
  "default_branch": "main",
  "workflows": [
    {
      "id": "engineering-ci",
      "workflow_name": "CI",
      "workflow_file": ".github/workflows/ci.yml",
      "events": ["push"],
      "required_for": ["any_non_docs_change"],
      "path_rules": ["**/*"],
      "evidence_classes": ["phpunit", "security", "mysql_concurrency", "migration_gate", "composer_audit", "frontend_build"],
      "allow_skipped_jobs_only_for_docs_only": true
    },
    {
      "id": "harness-harn09",
      "workflow_name": "Harness HARN-09 (MinIO healthcheck proof)",
      "workflow_file": ".github/workflows/harness-harn09.yml",
      "events": ["push"],
      "required_for": ["harness_or_local_harness_change"],
      "path_rules": ["deploy/local-harness/**", "scripts/harness/**", ".github/workflows/harness-harn09.yml"],
      "evidence_classes": ["harn09_hardening", "compose_contract", "registry_probe", "runtime_matrix", "harn09_artifact"]
    },
    {
      "id": "schema-contract-matrix",
      "workflow_name": "Schema Contract Matrix",
      "workflow_file": ".github/workflows/schema-contract-matrix.yml",
      "events": ["push"],
      "required_for": ["schema_contract_change"],
      "path_rules": ["modules/**/Database/Migrations/**", "modules/**/Infrastructure/Repositories/**", "modules/**/Application/Queries/**", "app/Commands/MigrationsGateCommand.php", "scripts/database/**", ".github/workflows/schema-contract-matrix.yml", "composer.json", "composer.lock"],
      "evidence_classes": ["mysql_84_schema", "mariadb_schema", "schema_parity", "migration_inventory", "foreign_keys", "unique_indexes"]
    }
  ],
  "unknown_workflow_policy": "report_and_require_registry_review",
  "missing_required_workflow_policy": "MISSING_EXPECTED_RUN"
}
```

Registry validation must prove that each workflow's path rules agree with its actual workflow YAML. If they drift, report `WORKFLOW_PATH_RULE_DRIFT`.

## 8. Registry 28 modules

Create `.github/audit/module-registry.json` using `docs/audit/MODULE-28-MASTER-INVENTORY.md` as the current domain inventory. The following 28 rows are the mandatory stable IDs and canonical names. Root/status data is the Wave A snapshot, not a permanent truth; the synchronizer must refresh roots from the current Git tree and flag changes.

| ID | Canonical domain | Known root at inventory snapshot | Snapshot status | Primary checklist focus |
|---:|---|---|---|---|
| 01 | Identity | `modules/Identity` | PRESENT — CI EVIDENCE | Token concurrency, session invalidation, MFA end-to-end gap, rate limits, SMTP/staging. |
| 02 | Catalog | `modules/Catalog` | PRESENT — CI EVIDENCE | Public/creator/admin reads and writes, cache invalidation, pagination, filters, sort, EXPLAIN. |
| 03 | Search | `modules/Search` | PRESENT — CI EVIDENCE | MySQL FULLTEXT, price/currency filtering, stable ordering, indexes, relevance and staging performance. |
| 04 | Engagement | `modules/Engagement` | PRESENT — CI EVIDENCE | Reviews, moderation, reports, wishlists, IDOR, permission grant, live moderation. |
| 05 | Content / Blog | NO STANDALONE ROOT FOUND | NO MODULE ROOT FOUND | Articles/pages/showcase, slug, sanitizer, scheduling, SEO, editorial policy. |
| 06 | Localization / Multi-Currency | NO STANDALONE ROOT FOUND; shared money primitives | NO MODULE ROOT FOUND (PARTIAL PRIMITIVES) | Locale resolution, translation/fallback, FX snapshots, rate locking, rounding, IDR route. |
| 07 | Creator | `modules/Creator` | PRESENT — CI EVIDENCE | Application transitions, ownership, payout-profile encryption, KYC decision. |
| 08 | Asset | `modules/Asset` | PRESENT — BLOCKED | M11–M15 agent-side work; S3, ClamAV, CDN, browser, HARN-09 exact-image proof. |
| 09 | Services Marketplace | NO STANDALONE ROOT FOUND | NO MODULE ROOT FOUND | Gigs, briefs, proposals, contracts, milestones, escrow, deliverables, IP, disputes. |
| 10 | Cart | `modules/Cart` | PRESENT — CI EVIDENCE | Atomic quantity update, repricing, TTL races, coupon interactions, concurrency. |
| 11 | Promotion | `modules/Promotion` | PRESENT — CI EVIDENCE (COUPON CORE) | Coupon reservation/rollback, redemption uniqueness, snapshots; do not infer affiliate campaigns. |
| 12 | Marketing | NO STANDALONE ROOT FOUND | NO MODULE ROOT FOUND | UTM, attribution, referral/affiliate, campaign, consent, commission reversal. |
| 13 | Checkout | `modules/Checkout` | PRESENT — CI EVIDENCE | State machine, idempotency, coupon reservation, currency/tax snapshots, guest checkout decision. |
| 14 | Order | `modules/Order` | PRESENT — CI EVIDENCE | State transitions, expiry/cancel races, snapshots, refunds, revocation, outbox. |
| 15 | Payment | `modules/Payment` | PRESENT — BLOCKED | Provider preflight, capture, webhook, idempotency, refunds, PayPal sandbox and IDR route. |
| 16 | Finance | `modules/Finance` | PRESENT — BLOCKED | Double-entry, settlement/refund allocation, payout claim/retry, owner financial policies. |
| 17 | Tax / Compliance | NO STANDALONE ROOT FOUND | NO MODULE ROOT FOUND | Jurisdiction, rule ports, tax snapshots, invoices, liability ledger, legal policy. |
| 18 | License | `modules/License` | PRESENT — BLOCKED | Template versioning, immutable order snapshot, entitlement, IP certificate, revocation policy. |
| 19 | Delivery | `modules/Delivery` | PRESENT — BLOCKED | One-time grant, redeem concurrency, expiry, entitlement re-check, bounded stream, S3 staging. |
| 20 | Support / Dispute | NO STANDALONE ROOT FOUND | NO MODULE ROOT FOUND | Tickets, evidence, SLA, dispute state, escrow freeze, chargeback and refund authority. |
| 21 | Integration Hub | NO STANDALONE ROOT FOUND | NO MODULE ROOT FOUND | Connectors, vault references, HMAC, replay, signing, SSRF, retries, provider governance. |
| 22 | Developer / Public API | NO STANDALONE ROOT FOUND | NO MODULE ROOT FOUND | Versioned routes, API keys/scopes, quotas, idempotency, partner policy and SLA. |
| 23 | Notification | `modules/Notification` | PRESENT — BLOCKED | Templates, outbox/retry/DLQ, SMTP, SPF/DKIM/DMARC, bounce handling. |
| 24 | Automation | NO STANDALONE ROOT FOUND | NO MODULE ROOT FOUND | Declarative JSON AST only, allowlists, idempotency, cooldown, approval and consent. |
| 25 | Analytics | `modules/Analytics` | PRESENT — CI EVIDENCE | Event coverage, PII, consent, deduplication, retention, aggregate consistency. |
| 26 | Operations | NO STANDALONE ROOT FOUND; primitives may be cross-cutting | NO MODULE ROOT FOUND (PARTIAL PRIMITIVES) | Readiness, scheduler, DLQ, maintenance/drain, metrics, alerts, runbooks, on-call. |
| 27 | Admin & Audit | `modules/Admin` | PRESENT — CI EVIDENCE | Privileged mutations, permission checks, audit events, redaction, maker-checker. |
| 28 | Settings | `modules/Settings` | PRESENT — PARTIAL | Operating-mode capability control plane, versioned config, resolver/guards, transitions. |

Mandatory JSON registry fields per module:

```json
{
  "id": "01",
  "name": "Identity",
  "roots": ["modules/Identity"],
  "inventory_source": "docs/audit/MODULE-28-MASTER-INVENTORY.md#2-master-28-module-gap-matrix",
  "evidence_rules": ["module_source", "routes", "controllers", "application", "domain", "migrations", "tests", "ci_run"],
  "document_targets": ["docs/audit/implementation/MODULE-EVIDENCE.csv", "docs/audit/MODULE-COMPLETION-MATRIX.md", "docs/audit/MODULE-FLOW-ACCEPTANCE.csv", "docs/audit/MODULE-RELEASE-GATES.md", "docs/audit/OWNER-VERIFICATION-CHECKLIST.md"],
  "owner_gate_policy": "never_close_from_ci_only"
}
```

For modules without a standalone root, `roots` must be an empty array and `repository_status` must remain `NO_MODULE_ROOT_FOUND` until a new read-only discovery and owner-approved implementation scope update the inventory. Cross-cutting primitives must be recorded as partial evidence, not silently counted as a module implementation.

### 8.1 Operating Mode cross-cutting registry

Register marketplace operating mode as a cross-cutting architecture audit, not a 29th module:

- `MOM-00`: read-only discovery.
- `MOM-01`: mode/capability registry.
- `MOM-02`: persistence/versioning.
- `MOM-03`: resolver/enforcement across HTTP, application, workers, CLI and scheduler.
- `MOM-04`: dynamic navigation plus direct-endpoint authorization.
- `MOM-05`: safe Single → Multi transition.
- `MOM-06`: safe Multi → Single transition.
- `MOM-07`: cache/events/operations consistency.
- `MOM-08`: full regression across modes and databases.

No CI signal may close owner decisions for initial mode, capability defaults, seller ownership/commission/settlement, maker-checker roles or transition disposition policy.

## 9. Documentation map — audit pack and checklist coverage

Create `.github/audit/documentation-map.json`. The registry must be complete for every tracked file beneath `docs/audit/**`. A wildcard entry may classify a file for human review, but it cannot imply that a checklist is satisfied.

### 9.1 Canonical project ledger

| Document | Evidence compared | Required checklist |
|---|---|---|
| `README.md` | Current main SHA, current verified CI evidence, links/status banners. | README baseline/run links match the latest code-carrying evidence; docs-only run is not presented as code-test evidence. |
| `docs/PROGRESS.md` | Commit diff, workflow runs, job outcomes, test counts, migration/schema results. | One progress row per landed wave; exact commit/run IDs; code vs docs-only distinction; skipped/failed intermediate runs preserved as history. |
| `docs/MEMORY.md` | Root-cause findings, failure logs, resolved CI feedback, accepted patterns. | Only durable engineering lessons; no invented root causes; secrets redacted; avoid duplicating transient run data. |
| `docs/SDD_LEDGER.md` | ADRs, DEC register, checkpoint status, risks, CI evidence and production gaps. | Decisions remain owner-controlled; statuses and risk register reconciled; evidence does not silently close owner TBDs. |
| `docs/ROADMAP.md` | Implemented features, module/test evidence, open waves and owner gates. | Roadmap status matches code evidence tier; planned work is not marked delivered from docs-only changes. |
| `docs/CHECKPOINTS.md` | Relevant suite evidence and module/checkpoint acceptance. | DONE requires cited evidence; CI-GREEN never implies staging/owner verification. |

### 9.2 Audit index and imported audit packs

| Document scope | Current path(s) / discovery rule | Required checklist |
|---|---|---|
| Audit pack index | `docs/audit/README.md` | All audit packages indexed; evidence vocabulary consistent; stale baseline claims explicitly superseded; W0–W6 owner/agent boundary accurate. |
| 28-module master inventory | `docs/audit/MODULE-28-MASTER-INVENTORY.md` | Exactly 28 stable domain rows; current root discovery evidence; missing-root language; agent-side vs owner-side gaps; MOM checkpoints; DEC/PV registers. |
| Original continuation/security-harness package | `docs/audit/handoff/**` (discover every tracked file) | Security layers A–F, E2E-ESC and operator/handoff checklist cross-reference actual tests and workflow jobs. Unimplemented tests remain TEST-PRESENT/MISSING, not VERIFIED-CI. |
| Original implementation-level package | `docs/audit/implementation/**` | Module evidence, resource CRUD/read matrix, blocker register and implementation audit carry source paths, symbols, tests and evidence tier. Historical baseline marked SUPERSEDED when appropriate, body retained. |
| Original business-flow package | `docs/audit/flow/**` | Master flows, module CRUD matrix and `FLOW-TEST-MATRIX.csv` rows align with current test paths and run IDs; negative paths and owner actions preserved. |
| Module evidence | `docs/audit/implementation/MODULE-EVIDENCE.csv` | Each of 18 current module roots has correct route/controller/application/domain/migration/test evidence; rootless domains are not fabricated into rows with fake paths. |
| Module completion | `docs/audit/MODULE-COMPLETION-MATRIX.md` | Eighteen implementation roots and six dimensions remain coherent; CI tier not conflated with production readiness; Wave A supersession notes preserved. |
| Flow acceptance | `docs/audit/MODULE-FLOW-ACCEPTANCE.csv` | Row-level test paths exist; `ci_run` uses the correct code-carrying run; test result and owner/agent columns remain intact. |
| Credential register | `docs/audit/MODULE-CREDENTIAL-REGISTER.md` | Credential names/config keys only; never values; provider gaps stay owner-side; no fabricated names for absent adapters. |
| Module release gates | `docs/audit/MODULE-RELEASE-GATES.md` | Global G1–G10 and per-module gates align with current evidence; cross-module order retained; production sign-off not inferred. |
| Owner verification | `docs/audit/OWNER-VERIFICATION-CHECKLIST.md` | Section A agent evidence separated from B–D owner sandbox/staging/production actions; no owner box checked from CI alone. |

### 9.3 Specialized audit packs

| Pack | Required paths / discovery patterns | Required checklist |
|---|---|---|
| HARNESS | `docs/audit/HARNESS/**`, including `HARNESS-AUDIT.md` and HARN-11 work order. | HARN-01..08 frozen status; HARN-09 static vs runtime status; HARN-10 registry access; HARN-11 classifier/failure fixtures; jobs/steps/fixtures and artifact digest; release gate remains OPEN when live matrix is blocked. |
| ASSET-S3 | `docs/audit/ASSET-S3/**`, including `ASSET-S3-AUDIT.md`. | S3-M01..M15 agent-side milestone evidence; CI run links and feedback rounds; production-gap register PG-S3 items; private storage, scanner, CDN and real-wire evidence tiers. |
| Financial / finance | Discover every tracked path matching `docs/audit/**/*FIN*`, `docs/audit/**/*FINANC*`, `docs/plans/**/*FIN*`, plus related `docs/runbooks/**`. | FIN-CP02 and financial finding register; ledger/settlement/refund/payout retry evidence; local/mock vs owner sandbox vs production status; credentialless constraints. Do not invent exact financial policy. |
| Storefront | Discover every tracked path matching `docs/audit/**/*STOREFRONT*`, `docs/plans/**/*STOREFRONT*`, plus storefront tests and progress entries. | FM-ST finding/checkpoint statuses, test path and evidence mapping, production email/provider gaps, docs baseline reconciliation. |
| Session reconciliation | `docs/audit/SESSION-*-DISCOVERY.md`, `docs/audit/SESSION-*-RECONCILIATION.md`, `docs/audit/SESSION-*-EVIDENCE-LEDGER.md` (and similarly named discovered files). | Findings remain traceable to discovery, RED reproduction, implementation commit, GREEN tests, CI run, artifacts and unresolved owner actions. Old narrative remains history; a later evidence correction is append-only. |
| External integrations / validation | Discover `docs/audit/EXTERNAL-INTEGRATION-PLAN.md`, `docs/audit/SERVER-SIDE-VALIDATION-MATRIX.md` and all matching audit documents. | PayPal/S3/ClamAV/SMTP/FX/API provider evidence tiers; mocks labelled MOCK; sandbox and production steps remain owner-side. |
| Runbooks | `docs/runbooks/**` | Backup/restore, deployment, load, scheduler, incident and WAV-01 procedures are consistent with code/CI evidence; execution is not claimed until run records exist. |
| Plans / remediation work orders | `docs/plans/**` | Each plan has a bounded scope, current baseline, allowed paths, RED/GREEN, test list, acceptance criteria, agent-side/owner-side split and closure language. Plans are not proof of implementation. |
| PRD / ADR / architecture | `docs/PRD*.md`, `docs/ADR/**`, architecture and design sources tracked under `docs/**`. | Runtime evidence may identify implementation drift, but cannot change accepted product/legal/financial decisions. Any specification change requires owner approval. |

### 9.4 Dynamic coverage rule for "all audit pack"

The synchronizer must run:

```bash
git ls-files 'docs/audit/**' 'docs/plans/**' 'docs/runbooks/**' 'docs/external/**' 'docs/history/**'
```

Classify each path as exactly one of:

- `ACTIVE_AUDIT_DOCUMENT` — mapped to one or more checklists;
- `ACTIVE_PLAN` — checked for baseline/acceptance/completion references;
- `ACTIVE_RUNBOOK` — checked for procedure/evidence-record contract;
- `HISTORICAL_REFERENCE` — immutable/read-only; may be cited but not updated;
- `SUPERSEDED_REFERENCE` — must carry an explicit superseded relationship;
- `GENERATED_OR_FIXTURE` — validated by its schema/parser, not Markdown status matching;
- `UNMAPPED_AUDIT_DOCUMENT` — must appear as a finding and cannot be silently ignored.

Registry completeness acceptance: every tracked file in these roots must match exactly one classification rule. Multiple document targets are allowed; duplicate classification is not.

## 10. Checklist and evidence rules

### 10.1 Evidence tiers

Use the repository's existing vocabulary and keep it explicit:

- `VERIFIED-CI`: a named test/gate exists and the exact cited green CI run executed it. This is not production verification.
- `TEST-PRESENT`: a relevant lane exists, but the cited evidence is weaker, partial or not run in the cited workflow.
- `CODE-ONLY`: source exists but sufficient test evidence is absent.
- `MANUAL-REQUIRED`: staging, provider, owner or production exercise remains.
- `BLOCKED`: execution could not occur; name the blocker and owner.
- `TBD`: owner decision open; never inferred from code defaults.
- `MISSING`: no implementation/evidence found after the required discovery.
- `N/A`: include a specific reason.

Overall module ladder (do not skip tiers):

`SCAFFOLDED → IMPLEMENTED → TESTED → CI-VERIFIED → INTEGRATION-VERIFIED → STAGING-VERIFIED → OWNER-VERIFIED → COMPLETE`.

### 10.2 Run result is not checklist result

- Workflow `conclusion=success` does not make every job/step `success`.
- A job skipped by `if:` is not an executed test.
- A live matrix skipped because registry access is denied is `BLOCKED`, not PASS.
- A test step passing unit fixtures does not prove a real provider or production service works.
- A green code CI run does not close owner-side items in Sections B–D.
- An artifact upload succeeding does not prove artifact contents are semantically valid; inspect and parse the artifact.
- An unavailable/expired artifact does not become an empty successful artifact.
- A docs-only CI no-op must not be cited as new code test evidence.

### 10.3 Checklist result vocabulary

Each rule produces one of:

`CURRENT`, `UPDATE_REQUIRED`, `WAITING_FOR_EVIDENCE`, `MISSING_EXPECTED_RUN`, `MISSING_EXPECTED_ARTIFACT`, `BLOCKED`, `OWNER_ACTION_REQUIRED`, `UNMAPPED_AUDIT_DOCUMENT`, `UNMAPPED_WORKFLOW`, `WORKFLOW_PATH_RULE_DRIFT`, `HISTORICAL_ONLY`, `NOT_APPLICABLE`.

The report also gives severity (`P0`–`P3`), confidence (`DIRECT`, `STRUCTURED`, `LOG_DERIVED`, `HEURISTIC_REVIEW`), and action mode (`FACTUAL_REFRESH`, `APPEND_ONLY`, `MANUAL_REVIEW`, `OWNER_DECISION`, `NO_CHANGE`).

## 11. Required evidence mappings by source workflow

### 11.1 CI (`ci.yml`)

Capture, where present:

- dependency installation and PHP/CI version;
- install gate;
- migration inventory, clean-DB pre-check, migrate --all, post-checks and migrate:status;
- migration evidence artifact contents;
- main PHPUnit test count/assertions/skips/errors/failures;
- Security suite count/assertions/skips/errors/failures;
- MySQL 8.4 concurrency count/assertions/skips/errors/failures;
- Composer audit status as record-only advisory evidence, not release-blocking policy;
- frontend build result;
- job/step timing and conclusion.

Map to:

- `docs/PROGRESS.md` — exact commit, run, test counts and pipeline disposition;
- `docs/MEMORY.md` — durable defect/CI feedback lessons only;
- `docs/SDD_LEDGER.md` — checkpoint, risk and decision status where a real finding changes them;
- `docs/CHECKPOINTS.md` and `docs/ROADMAP.md` — only affected checkpoint/phase rows;
- module evidence/completion/flow documents — only rows supported by actual test and source evidence;
- `docs/audit/README.md` — only when audit pack index/disposition changes.

### 11.2 Schema Contract Matrix

Capture:

- MySQL and MariaDB matrix job conclusions;
- inventory and migration count;
- table/column/PK/FK/unique/index counts;
- manifest digest and parity result;
- fixture/contract artifacts;
- failure output and exact failing schema path when available.

Map to schema contract docs and the affected module's migration/evidence row, plus PROGRESS/SDD ledger only when a new finding or closure is supported.

### 11.3 Harness HARN-09

Capture separately:

- hardening test suite results;
- compose-contract assertion result;
- registry probe result;
- live proof matrix job/step status;
- runtime status from manifest (`EXECUTED`, `BLOCKED`, `NOT_RUN`, etc.);
- H09-T01..T10 per-test result and reason;
- HARN-11 classifier outcome and evidence digest;
- artifact file-present/absent map and artifact digest;
- release gate state.

Map to `docs/audit/HARNESS/HARNESS-AUDIT.md`, HARN-11 work order/ledger, `docs/audit/README.md`, PROGRESS/MEMORY/SDD as justified.

Hard rule: `static contract PASS + registry denied + live matrix SKIPPED/BLOCKED` must remain `STATIC_ONLY_RUNTIME_BLOCKED`; it must never become HARN-09 CLOSED.

### 11.4 Unknown or newly-added workflows

Every Actions workflow run on the exact SHA is indexed, even when the workflow is not in the known registry. Unknown workflows are not automatically trusted as required release evidence. They produce `UNMAPPED_WORKFLOW` until a maintainer adds:

- workflow name and file path;
- path applicability;
- expected event(s);
- evidence classes;
- parser and fixture tests;
- mapped document/checklist targets.

## 12. Report contracts

### 12.1 `ACTIONS-EVIDENCE-INDEX.json`

Required top-level fields:

```json
{
  "schema_version": 1,
  "repository": "aqrorder-spec/fontmarket",
  "audit_head_sha": "<full-sha>",
  "code_evidence_sha": "<full-sha>",
  "audit_event": "workflow_run",
  "generated_at_utc": "<timestamp>",
  "changed_paths_digest": "<sha256>",
  "workflow_runs": [],
  "jobs": [],
  "steps": [],
  "logs": [],
  "artifacts": [],
  "missing_expected": [],
  "unknown_workflows": [],
  "collection_warnings": []
}
```

Every workflow/job/step/log/artifact reference must point back to an exact run ID, attempt, SHA and source. Store native GitHub HTML URLs when available.

### 12.2 `DOCS-UPDATE-PLAN.json`

Each update item must include:

```json
{
  "rule_id": "module-08-asset-ci-run",
  "document": "docs/audit/MODULE-28-MASTER-INVENTORY.md",
  "section": "## 2. Master 28-module gap matrix",
  "module_id": "08",
  "finding": "New code-carrying evidence is not cited by the current row",
  "current_value": "<observed-doc-value>",
  "evidence_value": "<verified-value>",
  "evidence_refs": [
    {"workflow_run_id": 0, "job_id": 0, "step": "<step-name>", "artifact_id": 0, "sha256": "<digest>"}
  ],
  "status": "UPDATE_REQUIRED",
  "severity": "P2",
  "confidence": "STRUCTURED",
  "action_mode": "FACTUAL_REFRESH",
  "owner_approval_required": false,
  "proposed_change": "Append an evidence refresh with the new code-carrying run; preserve prior run as history."
}
```

### 12.3 `DOCUMENTATION-CHECKLIST-REPORT.md`

Required sections:

1. Audit head SHA and code evidence SHA.
2. Source workflow run table (including unregistered workflows).
3. Collection completeness and log/artifact availability.
4. Engineering test outcomes and skipped steps.
5. Module 01–28 checklist table.
6. Audit pack coverage table.
7. Update-required documents with exact headings/rows.
8. Owner actions and production gaps that remain open.
9. Historical/superseded references needing review.
10. Warnings, missing runs/artifacts, parser failures and limits hit.
11. Explicit disposition: `IN_SYNC`, `UPDATES_REQUIRED`, `WAITING_FOR_EVIDENCE`, `BLOCKED_COLLECTION` or `REGISTRY_INCOMPLETE`.

### 12.4 `DOCS-AUDIT-SUMMARY.md`

Compact dashboard:

- number of workflows/jobs/steps inspected;
- number of logs read/unavailable/empty;
- artifacts inspected/expired/missing/invalid;
- modules covered out of 28;
- audit documents mapped/unmapped;
- checklist counts per status;
- documents requiring updates;
- owner actions unchanged/open;
- exact SHA and report artifact URL.

## 13. Security, credential and cost controls

### 13.1 Permissions

Phase 1 must request only:

```yaml
permissions:
  contents: read
  actions: read
```

Do not request `contents: write`, `pull-requests: write`, `checks: write`, `id-token: write`, deployments, packages or secrets access.

### 13.2 Credentialless boundary

- No payment, bank, PayPal, S3, Cloudflare/CDN, ClamAV, SMTP, webhook or production API credentials are needed.
- Use only the automatically issued read-only GitHub Actions token for Actions metadata/logs/artifacts.
- Never ask the owner to paste credentials into chat or commit them to the repository.
- Do not inspect or output repository secret values.
- If a source workflow's production validation requires a credential, preserve its skipped/blocked status and owner gap.

### 13.3 Cost limits

- No Composer install, npm install, PHP setup, database service, Docker service or engineering test commands in this workflow.
- Use Python standard library only in Phase 1; no `pip install` dependency.
- Do not rerun failed jobs or dispatch any source workflow.
- Collect only runs for the exact SHA and the source workflows required by path applicability; still index all Actions runs for that SHA.
- Paginate API results; use conditional requests/cache only where safe; do not poll continuously.
- Process logs in streams/temp storage; delete raw logs and downloaded artifact archives at job end.
- Upload only sanitized reports; retention 14 days.
- Apply per-run size caps and produce an explicit incomplete result when exceeded.
- Keep workflow timeout at 15 minutes initially; reaching timeout is `BLOCKED_COLLECTION`, not a clean report.

## 14. Phase 1 implementation sequence

### DOCS-SYNC-01 — Repository inventory and registries

- Re-read current `main` HEAD and compare against the stated baseline.
- Inventory all workflows from `.github/workflows/**` and every tracked file under docs/audit/plans/runbooks/external/history.
- Create and validate the three registries: module, documentation, workflow.
- Make all unmapped tracked audit documents visible.
- No workflow changes in this subtask.

**Acceptance:** all 28 module IDs occur once; discovered audit docs are fully classified; current workflow names and path rules match live YAML.

### DOCS-SYNC-02 — Cheap docs-only detection in CI

- Add `detect-changes` to `ci.yml`.
- Gate existing expensive `tests` job when `code_changed=false`.
- Preserve full CI for any non-documentation path or uncertain diff.
- Validate branch protection behavior with a docs-only test commit/PR.

**Acceptance:** docs-only run has cheap detector success and expensive tests skipped; code+docs run executes all existing steps.

### DOCS-SYNC-03 — Harness path gating

- Add push path filters to HARN-09.
- Keep manual dispatch.
- Confirm code changes in harness paths still trigger HARN-09; docs-only changes do not.

**Acceptance:** harness source change triggers; audit Markdown-only change does not; manual dispatch remains available.

### DOCS-SYNC-04 — GitHub Actions collector

- Implement paginated run discovery by exact SHA.
- Implement latest-attempt jobs and step metadata retrieval.
- Implement full available job log retrieval and safe redaction.
- Implement artifact inventory, download, ZIP safety and parsers.
- Capture every run on SHA; unknown workflows are flagged.

**Acceptance:** fixture tests prove pagination, attempts, skipped steps, expired artifacts, redirect safety, size caps and secret redaction.

### DOCS-SYNC-05 — Evidence normalizer and parsers

- Implement structured parsers for CI, Schema Contract Matrix and HARN-09.
- Parse JUnit/XML and migration/schema JSON artifacts where present.
- Preserve skipped runtime matrix, registry denial, BLOCKED and owner gaps.
- Attach exact run/job/step/artifact provenance.

**Acceptance:** each parser has fixture inputs for success, failure, skipped, malformed and missing evidence.

### DOCS-SYNC-06 — Checklist comparator

- Compare source path changes and normalized evidence to each 28-module row and audit pack checklist.
- Detect stale run IDs, stale SHA references, missing test paths, missing artifacts, status mismatch and missing owner gaps.
- Never close business/production decisions.
- Generate per-document proposed updates.

**Acceptance:** deterministic output for identical fixtures; no rule can mark an owner gate complete based on CI-only evidence.

### DOCS-SYNC-07 — Workflow and report-only rollout

- Add `docs-audit-sync.yml`.
- Enable read-only permissions.
- Upload sanitized report artifact.
- Run against at least one code-carrying commit and one docs-only commit.
- Compare its findings manually with current audit pack state.

**Acceptance:** no source tests are rerun; reports include all expected data; no documentation file is modified by the workflow.

## 15. Acceptance test matrix

All tests below are required before Phase 1 is accepted.

### 15.1 Registry and discovery

| ID | Test | Expected result |
|---|---|---|
| AT-001 | Module registry has 28 IDs, `01`–`28`, no duplicates. | PASS only when exactly 28 canonical domains are present. |
| AT-002 | Every module has root/status/evidence/document fields. | Missing field fails registry validation. |
| AT-003 | Rootless domains remain empty-root / `NO MODULE ROOT FOUND`. | No false module root is invented. |
| AT-004 | Inventory current Git tree and compare with snapshot roots. | Added/removed/renamed roots become findings; snapshot is not silently treated as current. |
| AT-005 | Discover all tracked audit/plan/runbook/external/history files. | Every path classified exactly once; unmapped active audit files fail completeness gate. |
| AT-006 | Registry references nonexistent active document. | `MISSING_DOCUMENT_TARGET`; never ignore. |
| AT-007 | Workflow registry name/path differs from workflow YAML. | `WORKFLOW_PATH_RULE_DRIFT`. |

### 15.2 Change detection and cost behavior

| ID | Test | Expected result |
|---|---|---|
| AT-008 | Commit changes only `docs/audit/**`. | CI detector reports docs-only; expensive engineering job is skipped. |
| AT-009 | Commit changes only `docs/PROGRESS.md` and `README.md`. | Docs-only; no PHPUnit/MySQL/frontend execution. |
| AT-010 | Commit changes PHP plus Markdown. | Full engineering CI runs. |
| AT-011 | Commit changes migration/repository/query path. | CI + Schema Contract Matrix expected per path rules. |
| AT-012 | Commit changes `scripts/harness/**`. | HARN-09 expected; source workflow runs normally. |
| AT-013 | Commit changes audit Markdown only. | HARN-09 not triggered. |
| AT-014 | Diff base is absent/zero or git diff fails. | Fail closed to `code_changed=true`. |
| AT-015 | Manual workflow dispatch. | Exact supplied SHA validated; no source workflow is rerun. |

### 15.3 Actions collection

| ID | Test | Expected result |
|---|---|---|
| AT-016 | More than 100 workflow runs across fixture pages. | All pages fetched; no truncation. |
| AT-017 | Same SHA has CI, HARN-09 and Schema Matrix runs. | All indexed in one evidence index. |
| AT-018 | Run with different SHA/branch/fork. | Excluded from code-evidence set and explained. |
| AT-019 | Rerun has attempt 2. | Latest attempt jobs used; attempt 1 kept only as history. |
| AT-020 | One job skipped while workflow conclusion success. | Job/step remains `skipped`; no false PASS. |
| AT-021 | Expected workflow still queued/in progress. | `WAITING_FOR_EXPECTED_WORKFLOWS`; later source completion causes a new sync. |
| AT-022 | Applicable workflow absent after expected runs finish. | `MISSING_EXPECTED_RUN`. |
| AT-023 | Unregistered workflow run exists for SHA. | `UNMAPPED_WORKFLOW` finding. |
| AT-024 | API pagination rate-limit/permission failure. | `BLOCKED_COLLECTION` with exact error category; no false current status. |

### 15.4 Logs and artifacts

| ID | Test | Expected result |
|---|---|---|
| AT-025 | Successful job has complete log. | Full available log read; digest/size/parser status stored. |
| AT-026 | Failed/cancelled/skipped job log. | Read if exposed; exact job/step conclusion preserved. |
| AT-027 | Empty or expired log. | `EMPTY` / `EXPIRED`, not PASS. |
| AT-028 | Log contains bearer token/JWT/password/signed URL. | Sanitized output contains no secret; redaction count recorded. |
| AT-029 | Log redirect points to non-GitHub host. | Download refused; token never forwarded. |
| AT-030 | Artifact is valid JSON/CSV/JUnit. | Parsed with artifact ID and digest provenance. |
| AT-031 | Artifact ZIP path traversal/symlink/bomb fixture. | Rejected safely; `ARTIFACT_INVALID` or limit status. |
| AT-032 | Artifact expired or missing. | Exact missing/expired status; never treated as empty-success. |
| AT-033 | Artifact exceeds size limits. | Limit outcome recorded; report cannot claim complete evidence. |
| AT-034 | Raw log contains unredacted secret. | Raw log is not uploaded or written to repo; output redacted. |

### 15.5 Evidence parsing and status correctness

| ID | Test | Expected result |
|---|---|---|
| AT-035 | Main CI success with all expected test jobs executed. | Correct suite counts and CI evidence tier. |
| AT-036 | Main CI workflow success but tests job skipped. | Not classified as code-test VERIFIED-CI. |
| AT-037 | Schema Matrix MySQL pass + MariaDB fail. | Parity is failure; report both engine outcomes. |
| AT-038 | Harness static PASS + registry denied + live matrix skipped. | `STATIC_ONLY_RUNTIME_BLOCKED`; HARN-09 OPEN. |
| AT-039 | HARN-11 classifier tests pass but no live MinIO run. | HARN-11 agent-side CI may be complete; HARN-09 runtime remains owner-blocked. |
| AT-040 | Composer audit record-only step has advisories. | Record warning/owner triage; do not mark engineering job failed if workflow design says record-only. |
| AT-041 | Test count changes without JUnit artifact but logs show metrics. | Mark `LOG_DERIVED`, lower confidence; do not invent detailed suite breakdown. |
| AT-042 | Missing parser or malformed artifact. | `PARSER_WARNING` / `MISSING_EVIDENCE`; never PASS. |

### 15.6 Documentation comparison

| ID | Test | Expected result |
|---|---|---|
| AT-043 | New code-carrying SHA/run not cited in current progress row. | `UPDATE_REQUIRED` for exact document/section. |
| AT-044 | Docs-only commit follows a code commit. | `audit_head_sha` and `code_evidence_sha` differ; latest code CI is cited, docs no-op is not. |
| AT-045 | Existing document has older CI run but preserves history. | Recommend append-only evidence refresh; do not overwrite historical row. |
| AT-046 | Owner decision remains OPEN in SDD ledger. | It stays `OWNER_ACTION_REQUIRED`, regardless of green CI. |
| AT-047 | Production verification row is OPEN but tests pass with mocks. | It stays OPEN; report mock evidence separately. |
| AT-048 | All 28 modules have evidence only for 18 roots. | 10 rootless domains remain `NO MODULE ROOT FOUND`; no inferred completion. |
| AT-049 | Engagement historical MISSING claim conflicts with Wave A correction. | Treat current Wave A row as current; preserve explicitly superseded historical text. |
| AT-050 | Identical inputs are processed twice. | Deterministic report data except generation timestamp/run ID; no duplicated checklist changes. |
| AT-051 | Unmapped active audit doc exists. | `UNMAPPED_AUDIT_DOCUMENT`; registry-incomplete disposition. |
| AT-052 | Report generator proposes owner policy edit. | Test must fail; owner-policy documents are manual/owner-controlled. |

### 15.7 Workflow security and no-rerun guarantees

| ID | Test | Expected result |
|---|---|---|
| AT-053 | `workflow_run` from fork/PR event. | Workflow does not process it as trusted main evidence. |
| AT-054 | Synchronizer workflow checks its own completion. | It is not in its source workflow trigger; no recursion. |
| AT-055 | Collector code inspects downloaded artifact. | No artifact code is executed. |
| AT-056 | Synchronizer runs. | No `workflow_dispatch`, rerun endpoint or engineering test command is invoked. |
| AT-057 | Token permissions inspected. | Only `actions: read`, `contents: read`. |
| AT-058 | Docs-only commit executes source workflows. | CI detector only; HARN-09 and schema matrix not scheduled unless their actual code path filters match. |

## 16. Acceptance gate and closeout wording

Phase 1 may be marked `AGENT_SIDE_COMPLETE` only when:

- all 28 module registry rows validate;
- every tracked active audit document is mapped or explicitly reported unmapped;
- current workflow registry agrees with actual YAML path filters;
- docs-only CI skips expensive work without breaking required branch checks;
- HARN-09 no longer starts on docs-only pushes;
- the collector reads all available job logs and artifacts for the exact expected runs;
- pagination, attempts, redirects, redaction, artifact safety and limit handling pass tests;
- the comparator produces exact evidence-backed document update items;
- HARN-09/HARN-10/HARN-11 statuses remain correctly distinct;
- owner decisions and production-verification gaps never close from CI-only evidence;
- output artifacts contain sanitized reports only;
- no engineering tests/build/runtime proof are rerun by Docs Audit Sync;
- at least one real code-carrying commit and one docs-only commit are validated end-to-end;
- no audit document is automatically edited and no PR is created during Phase 1.

Required closeout statement:

> DOCS-AUDIT-SYNC Phase 1: IMPLEMENTED / REPORT-ONLY. The synchronizer reads Actions evidence for exact commits, inspects available job logs and artifacts, validates 28-module and audit-pack checklist coverage, and produces a documentation update plan. Docs-only commits skip expensive engineering jobs. The synchronizer does not rerun tests, edit documentation, close owner/production gaps, or create pull requests. `IN_SYNC` means documentation matches available evidence; it does not mean production readiness.

## 17. Phase 2 (not authorized by this work order)

Only after Phase 1 is stable and the owner explicitly authorizes it:

- allow factual-only append/update operations for approved fields (commit SHA, run ID, suite counts, artifact digest, deterministic workflow status);
- preserve old evidence rows as history and append supersession notes;
- generate a branch and pull request for human review;
- keep `contents: write` and `pull-requests: write` in a separate workflow with explicit manual dispatch and a narrow path allowlist;
- never auto-merge;
- never edit SDD business decisions, owner sign-off, production status, legal policy, financial rules or credentials.

Phase 2 must use a separate workflow and separate token permissions. Do not add write permissions to the Phase 1 reader.

## 18. Agent execution rules

The implementation agent must:

1. Re-scan current `main` before changing files; baseline `345dc5e` is only the work-order reference.
2. Inspect all existing workflow files and branch protection requirements.
3. Produce a plan and tests before implementing.
4. Keep source workflows unchanged beyond the minimal docs-only gating described here.
5. Keep the 28-module registry derived from the current master inventory; do not improvise new module names or declare rootless domains implemented.
6. Keep all owner-side and production gaps open unless separate owner evidence is supplied.
7. Use fixtures for API pagination, logs, artifacts and document comparisons; never fabricate real GitHub run IDs.
8. Run only the synchronizer's unit/contract tests during implementation. Do not rerun application suites merely to produce fresh evidence.
9. Report exact changed paths, RED/GREEN results, workflow run IDs, report artifact ID, current HEAD SHA and any unavailable evidence.
10. Do not claim complete evidence collection if API pagination, logs, artifacts or a required workflow are missing.

**Final rule:** Docs Audit Sync is a reader and reconciler, not another engineering CI pipeline. If its implementation starts PHP, Composer, npm, MySQL, MariaDB, Docker, MinIO or application test commands, it violates this work order.
