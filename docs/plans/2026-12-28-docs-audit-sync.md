# DOCS-AUDIT-SYNC Phase 1 — Evidence-Driven Documentation Synchronizer Plan (test-first)

**Date:** 2026-12-28 (Asia/Jakarta)
**Batch:** DOCS-AUDIT-SYNC — P1 "CI cost reduction and audit evidence consistency"; the pre-Wave-B work order (user directive: "sebelum ke wave B jalankan").
**Mandate:** [DOCS-AUDIT-SYNC-IMPLEMENTATION.md](../audit/DOCS-AUDIT-SYNC/DOCS-AUDIT-SYNC-IMPLEMENTATION.md) — the uploaded work order, filed verbatim (sha256 `fbdd3045…`). Phase 1 is **report-only**: the synchronizer reads GitHub Actions evidence, compares it with the audit documentation, and produces a deterministic update plan. It never reruns engineering suites, never edits audit documents, never creates pull requests, and never closes owner/production gates.

**Baseline (first-hand re-read, zero assumption):** HEAD `345dc5e0a50df40975115d8f943421b89081cf71` (Wave A closure, docs-only), worktree clean. CI pairs re-verified via `actions/runs?head_sha=<full>`: HEAD → CI `52291712722` SUCCESS + HARN-09 `52291712671` SUCCESS; the HARN-11 closure push `6b08565` → CI `52287151418` SUCCESS + HARN-09 `52287151428` SUCCESS (the previously unconfirmed pair — now confirmed). The work-order reference baseline `345dc5e` IS current HEAD.

**REA findings beyond the work-order baseline table (first-hand):**
- `.github/workflows/asset-s3-local-proof.yml` — a **fourth source workflow** (`Asset S3 local proof (S3-M10)`, push with its own path filters + `workflow_dispatch`, uploads `s3-local-proof-evidence`) exists in the live tree but is absent from the work order §1/§7 tables. It is registered as a source in `workflow-registry.json` and added to the synchronizer's `workflow_run` trigger list; otherwise its runs would surface as `UNMAPPED_WORKFLOW` noise and its evidence would never trigger a final sync pass.
- `docs/audit/` Wave A deliverables are on disk (`MODULE-28-MASTER-INVENTORY.md` etc.); the module registry is seeded from that inventory exactly as the work order §8 mandates (28 stable rows; rootless domains keep `roots: []`).
- `ci.yml` facts: `tests` is the single expensive matrix job (PHP 8.4/CI4 4.7, MySQL 8.4 service, migration gates + 3 PHPUnit suites + composer audit + frontend build); no path filters today; artifact `migration-gate-evidence`.

**Frozen scope (allowed paths only):** `.github/workflows/ci.yml` (add `detect-changes` + gate `tests` + always-on summary job; existing matrix/services/steps/commands byte-identical), `.github/workflows/harness-harn09.yml` (push path filter only; `workflow_dispatch` retained), `.github/workflows/docs-audit-sync.yml` (new), `.github/audit/*.json` (new registries), `scripts/docs-audit-sync/**` (new tool + tests + fixtures + schemas), append-only audit/plan/ledger documentation. **No application, schema, migration, harness-script or deploy path is touched** (PK/FK audit: N/A — zero schema paths; the standing mandate rule is recorded, not silently skipped).

## 1. What this batch must answer

1. **Docs-only pushes are cheap** (§6): CI keeps its check context but skips the expensive `tests` job when only `docs/**`, `README.md`, `.github/audit/**` changed; HARN-09 stops firing on docs-only pushes (path-filtered push + retained dispatch).
2. **Evidence is collected, not rerun** (§0/§4): a new `workflow_run`-triggered synchronizer indexes every Actions run for the exact `code_evidence_sha` (all pages, all jobs/steps, job logs with redaction, artifacts with ZIP safety), separates `audit_head_sha` from `code_evidence_sha`, and compares the evidence against the 28-module registry, the documentation map and the canonical ledgers — producing the §3 report set as a workflow artifact only.
3. **Status honesty** (§10/§11): workflow success ≠ job success ≠ checklist pass; `STATIC_ONLY_RUNTIME_BLOCKED` can never become HARN-09 CLOSED; owner gates never close from CI-only evidence.

## 2. Design (agent-side, within the frozen boundaries)

- **Two SHA values** (`audit_head_sha` vs `code_evidence_sha`, §4.1): resolved by `sync.py resolve-target` from the event JSON with trust checks (same-repository, `main` branch, `push` source event; dispatch SHA must be an ancestor of the default-branch tip). The code-evidence walk is first-parent, fail-closed (merge/root/empty diff ⇒ code-carrying), with the docs-only allowlist `docs/**`, `README.md`, `.github/audit/**` — the exact complement of the `ci.yml` detector's `case` allowlist.
- **Collector** (`github_api.py`): stdlib-only, read-only, token never forwarded to non-GitHub redirect hosts (validated allowlist: `api.github.com`, `github.com`, `*.githubusercontent.com`, `*.blob.core.windows.net`; https only). Pagination follows `Link: rel="next"` to exhaustion; API failure ⇒ `BLOCKED_COLLECTION` with an exact error category (never a false CURRENT). Latest attempt only; earlier attempts stay history.
- **Logs** (`logs.py`): per-job retrieval states `READ/EMPTY/UNAVAILABLE/EXPIRED/PERMISSION_DENIED/NOT_APPLICABLE`; 11 redaction classes (bearer/basic, AWS keys, JWT, GitHub PAT shapes, URL userinfo, secret query params, private-key blocks, connection strings, `${{ secrets.* }}` refs, signed URLs); sha256 + byte count + redaction count + warnings recorded; only sanitized findings enter reports; raw logs stay in temp and are never uploaded.
- **Artifacts** (`artifacts.py`): paginated inventory; per-artifact/per-run caps (100 MB compressed / 500 MB expanded / 10k entries / 20 MB per text file / 100 MB logs per run); ZIP safety rejects absolute paths, `..`, symlinks, entry-count and compression-ratio bombs; allowlisted text formats parsed (`.json/.jsonl/.csv/.xml/.md/.txt/.log/.sarif`), binaries inventoried only; `MISSING_EXPECTED_ARTIFACT`/`ARTIFACT_LIMIT_EXCEEDED` never convert to PASS.
- **Registries** (`.github/audit/`): `workflow-registry.json` (4 sources + the synchronizer self-registered as **consumer** so its own `workflow_run`-triggered runs on the same SHA are indexed without `UNMAPPED_WORKFLOW` noise — no recursion: it is not in its own trigger list), `module-registry.json` (28 stable rows from the Wave A master inventory + MOM-00..08 cross-cutting), `documentation-map.json` (explicit §9.1–9.3 entries + glob classification rules; §9.4 dynamic coverage over `git ls-files` with exactly-one-classification and `UNMAPPED_AUDIT_DOCUMENT` fallback).
- **Comparator** (`compare.py`): deterministic rules (workflow-run coverage, path-rule drift vs live YAML, module-root freshness, audit-doc coverage, missing document targets, README baseline, latest progress row cites the code-carrying evidence, ledger secret hygiene, MODULE-EVIDENCE `ci_run` refs, HARN-09 runtime hard rule, artifact availability). Every result carries §10.3 status/severity/confidence/action-mode; heuristic text matches raise findings but never close items; owner-policy documents only ever get `MANUAL_REVIEW`/`OWNER_DECISION` action modes.
- **Overall disposition** (§12.3): `BLOCKED_COLLECTION` > `REGISTRY_INCOMPLETE` > `WAITING_FOR_EVIDENCE` > `UPDATES_REQUIRED` > else `IN_SYNC`.

### 2.1 Documented adaptations (all within the work order's own escape clauses)

1. `asset-s3-local-proof.yml` registered as a 4th source + added to the `workflow_run` trigger list (it exists in the live repo; the work-order §1/§7 table predates/omits it — §11.4 explicitly contemplates maintainer-side registry additions).
2. Docs Audit Sync self-registered as a `consumer` workflow (§5.1 anti-recursion preserved: not in its own trigger list; its runs on the same SHA are indexed, never required).
3. `ci-summary` always-on job added (§6.1's conditional escape clause: branch protection state is not inspectable with read-only credentials, so the fail-safe always-run context is provided rather than starting the expensive job to satisfy protection).
4. A self-test step runs the stdlib unittest suite at the start of every sync invocation (satisfies DOCS-SYNC-04..06 acceptance without touching any `ci.yml` test command; §13.3 cost rules respected — pure stdlib, seconds).
5. A 9th report file `reports/CHECKLIST-RESULTS.json` (validated by `checklist-report.schema.json`) accompanies the 8 §3-required files — all 8 required files remain present.

## 3. RED/GREEN discipline and subtask mapping

| Work-order subtask | This batch's lanes |
|---|---|
| DOCS-SYNC-01 registries | `test_28_module_registry.py` (AT-001..004, AT-048), `test_registry.py` (AT-005..007) |
| DOCS-SYNC-02 cheap CI | `git_diff.py` docs-only resolution lanes in `test_docs_only_sha.py` (AT-008..010, AT-014) + live validation on the closure push (docs-only: detector green, `tests` skipped) |
| DOCS-SYNC-03 harness gating | `test_workflow_selection.py` applicability lanes (AT-011..013) + live: this batch's push fires HARN-09 (workflow file changed); the docs-only closure push does NOT (path filter) |
| DOCS-SYNC-04 collector | `test_run_pagination.py` (AT-016..024), `test_job_steps.py` (AT-019/020 + MISSING_STEP), `test_log_redaction.py` (AT-025..029, AT-034), `test_artifact_download.py` (AT-030/032/033), `test_artifact_zip_safety.py` (AT-031, AT-055) |
| DOCS-SYNC-05 parsers | `test_parsers.py` (AT-035..042 — success/failure/skipped/malformed/missing fixtures) |
| DOCS-SYNC-06 comparator | `test_checklist_compare.py` (AT-043..052), `test_evidence_provenance.py` (AT-018/019, AT-050 determinism) |
| DOCS-SYNC-07 rollout | `docs-audit-sync.yml` + live end-to-end: code-carrying push (this batch) and docs-only push (closure) both produce sync artifacts; `test_report_statuses.py` (§12 contracts + §16 wording) |
| trust/dispatch | `test_resolve_target.py` (AT-015, AT-053) |

RED is recorded before any implementation module exists (all lanes import-fail, exactly the predicted set); GREEN requires 100% of the suite plus the live CI pair + sync artifacts.

## 4. Acceptance and closure

Phase 1 closes only when §16's gate holds: registries validate; docs-only CI skips the expensive job without breaking check contexts; HARN-09 silent on docs-only pushes; collector reads all available evidence for the exact SHA; comparator output is deterministic and evidence-backed; HARN-09/HARN-10/HARN-11 stay distinct; owner gaps stay open; artifacts are sanitized-only; no tests rerun; **both a code-carrying and a docs-only commit are validated end-to-end**; no automatic edits, no PRs. The §16 closeout statement is then recorded verbatim. HOLD gates unchanged: HARN-09 runtime stays OPEN (owner registry secrets / runbook §5 evidence pack); Wave B starts only after this batch closes and on the user's go.
