# WO Phase 7 — Evidence and Dashboard Integrity (§10) — SPEC / PLAN / SDD

**Work order:** `docs/plans/2026-12-30-wo-28-domain-completion-commerce-e2e-demo-live-site.md` §10 (Phase 7), §16 (final handoff).
**Batch id:** WO-PHASE-7 · 2026-12-31 · branch `main`.
**Entry state (first-hand, this session):** remote `main` HEAD `befb92b43dc1c524487151e1e57da816f827e439` (docs-only, Phase 5 push evidence); code-carrying SHA `da47b6e56d99ecd5cc7b53c9336d6e3878d2878e` (WO Phase 5 close). Verified first-hand through the Actions API this session:

- CI run `52839620894` @ `da47b6e56d99…` — completed/success, event push, attempt 1; job `PHP 8.4 / CI4 4.7` success with every step success (`Syntax gate`, migration gate chain, `Run tests`, `Security harness suite`, `MySQL 8.4 concurrency suite`, `CommerceE2E suite`, evidence uploads, composer audit, `Frontend build`).
- Browser Agent Smoke run `52839621043` @ the same SHA — completed/success; job `PHP 8.4 / agent-browser — five journeys on the isolated app` success (migrate, seed, serve, smoke, check-run publish, evidence upload each success).
- Docs Audit Sync runs `52839625512` and `52841886566` @ the same SHA — completed/success.
- Historical phase runs re-verified: `52813000795` @ `30299aa` (Phase 4), `52799467362` @ `63a79e5` (Phase 3), `52833213080` @ `8706450`, `52838478576` @ `7db9dc5` (Phase 5 intermediate).

## 0. SPEC — what §10 requires of this batch

1. **§10.1 — reconcile the twelve evidence sources from the exact SHA:** the 28-domain register CSV, the master inventory, the module completion matrix, `MODULE-FLOW-ACCEPTANCE.csv` (upgraded to the full §10.1 column contract: `flow_id,module/domain,actor,precondition,action,expected_result,negative_path,test_path,test_type,adapter_mode,evidence_tier,code_sha,ci_run,job_name,artifact_or_log,responsibility,owner_blocker,next_action`), release gates, credential register, owner verification checklist, external integration plan, SDD ledger, checkpoints, PROGRESS, and the README status pointer.
2. **§10.2 — no stale evidence propagation:** CI_PASS only with an exact SHA/job/workflow that actually ran and passed; skipped jobs are never passes; docs-only no-ops are never new test evidence; renamed/deleted test paths updated; **a validator** that checks every referenced test path exists and every CI run ID is bound to the documented SHA/job/workflow; historical CI evidence kept but labeled.
3. **§10.3 — five reports:** `28-DOMAIN-STATUS-REPORT.md`, `COMMERCE-E2E-EVIDENCE-REPORT.md`, `BROWSER-STAGING-SMOKE-REPORT.md` (staging smoke = `NOT_RUN`), `DEMO-LIVE-SITE-READINESS-REPORT.md`, `OWNER-PENDING-VERIFICATION-REGISTER.csv`.
4. **§16 — the concise decision report** to the owner at batch close (delivered in the session's final message; its facts mirrored into the master inventory §16 block).

### In-flight deviation (recorded, 2026-12-31)

The first push (`97cf7de`, CI run `52975406311`) failed `Run tests` with exactly two failures, both root-caused first-hand from the downloaded job log and both fixed in the follow-up commit: the Engagement docs-consistency gate had pinned the flow CSV's pre-WO schema and was migrated to the §10.1 contract (guard intent preserved); and a time-bomb fixture (`CheckoutCouponFlowTest`'s hard-coded `expires_at = 2026-12-31 12:00:00` detonated at noon UTC the day of this batch) plus the same-class `CouponRepositoryTest` window (~10 h from detonating) were defused to computed windows. **The batch therefore touches three TEST paths in addition to docs/tooling — zero application/production paths, zero migrations; PK/FK posture unchanged.** The remaining hard-coded-date family is recorded in MEMORY Lesson 47 for the next code-carrying batch.

### Non-goals / boundaries (amended)

- No APPLICATION-code change of any kind (three TEST paths adjusted in the in-flight deviation above, recorded);
 no migration (zero schema paths — PK/FK posture audit N/A by diff, recorded in the ledger row); no credentials requested/echoed/committed; no owner gate closed; no decision invented; no staging/production touch. Visual/VLM skills are **not** triggered by this batch: it produces no new UI and no new screenshots — the browser/VLM evidence of Phase 5 is cited from its recorded results (the inventory §15 and the check runs), never re-claimed.

## 1. PLAN — execution steps

| # | Step | Output | Verification |
|---|---|---|---|
| 1 | Re-fetch remote + establish the exact SHA pair (done at entry) | this doc's entry state | Actions API first-hand |
| 2 | Upgrade `MODULE-FLOW-ACCEPTANCE.csv` to the 19-column contract; refresh every row's evidence to the exact SHA; add rows for the six production-wiring lanes (Phase 3), the three CommerceE2E classes (Phase 4) and the five browser journeys (Phase 5) | the new matrix (114 rows) | every `test_path` exists on disk; every run ID verified first-hand |
| 3 | Author `scripts/docs-audit-sync/flow_matrix.py` — the §10.2 validator (schema, enums, flow ids, path existence, CI-row completeness, owner-row blockers, historical labeling, optional Actions-index cross-check) + `tests/test_flow_matrix.py` self-test | validator + tests | `python3 -m unittest` green locally |
| 4 | Wire the validator into `.github/workflows/docs-audit-sync.yml` after the collection step (it consumes `ACTIONS-EVIDENCE-INDEX.json` + the resolved code-evidence SHA) | the workflow step | the batch's own post-push Docs Audit Sync run executes it green |
| 5 | Refresh the register CSV (`evidence_sha` → the batch's code-carrying head at close; stale WO-phase next-actions reconciled) | register | `domain_register.py` green |
| 6 | Reconcile the other ten documents append-only + README pointer | the 12 documents | each cites the exact SHA/run |
| 7 | Write the five §10.3 reports | five files | §10.3 acceptance fields |
| 8 | Commit (code: validator+tests+workflow; matrix and docs ride the same push) → push with the owner PAT → watch CI + Docs Audit Sync first-hand → docs-only follow-up commit refreshing the matrix/register/report evidence to the batch's own verified runs (the established push-evidence pattern) | two commits, both green | Actions API first-hand at each step |
| 9 | §16 decision report + repo MEMORY row + agent memory | chat + MEMORY.md | — |

## 2. SDD ledger for this batch

| Decision | Value | Rationale |
|---|---|---|
| Evidence citation unit | exact code-carrying SHA + run ID + job name + step (from the jobs API), never "latest" | §10.2 |
| Matrix tier vocabulary | §1.3 tiers for executed rows (`CI_PASS`, `TEST_PRESENT`); §1.2 statuses for non-executable rows (`NOT_RUN`, `BLOCKED`) — mock rows keep `CI_PASS` for the execution fact with `adapter_mode=mock_protocol` carrying the mock disclosure (never a provider-integration claim) | §1.3 consistency; the old `VERIFIED-CI/MOCK-CONTRACT` vocabulary pre-dates the WO |
| Drift tripwire | rows citing a SHA older than the current code-evidence SHA must carry `historical` in `artifact_or_log`; rows citing the current SHA are cross-checked against the collected Actions index (run present, success, head_sha match, job name among that run's successful jobs) | §10.2 "validator that checks run IDs match the documented SHA/job/workflow", without breaking the repo's docs-advance-past-code pattern |
| Browser rows' SHA | the browser rows cite `da47b6e` + run `52839621043` labeled historical after the Phase 7 push: the smoke workflow triggers on application paths only, so it does not run for this docs/validator batch | §10.2 "a later successful run cannot retroactively prove a skipped lane" — the reverse: no run at the new SHA exists to cite |
| Staging | recorded `NOT_RUN` everywhere (no staging environment exists; the staging workflow requires an owner-provisioned URL) | §8.5/§10.3 |
| Demo/live-site | the deployed public demo (ZCode Sites, `demo/live-site` branch) is reported in its tier; `main` carries no deploy pipeline; production = not configured | §9.1/§9.4 |
| Push shape | one code-carrying commit (validator + tests + workflow + the reconciled matrix/docs), then one docs-only evidence commit recording the batch's own verified runs — the repo's established phase pattern | the batch's own CI run becomes citable evidence |
| PK/FK | zero migration paths in this batch (docs + Python + YAML only); posture unchanged — `schema-contract.json` untouched; the Wave B dispatch stands | standing mandate |

## 3. Acceptance criteria (from §10 + §15 "Evidence truth")

- [x] All twelve documents reconciled at the exact SHA with run IDs verified first-hand.
- [x] The flow matrix carries the full §10.1 column contract for every row.
- [x] A validator checks test-path existence and run-ID/SHA/job binding, is wired into CI, and has a self-test.
- [x] The five §10.3 reports exist with summary, exact SHA, commands, run/job IDs, failures, skips, limits, owner blockers, disposition.
- [x] Historical evidence labeled; skipped lanes never passes; staging stays `NOT_RUN`.
- [x] §16 decision report delivered with separate counts, never one completion percentage.
- [x] Zero credentials, zero owner gates closed, zero decisions invented, zero schema paths.
