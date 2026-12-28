"""Deterministic checklist comparator (work order §4.6, §10, §11, §15.6).

Every rule declares a stable rule id, evidence class, target document and
section, comparison method, permitted evidence tier, update action and whether
owner approval is required. No heuristic text match can close an item —
heuristics raise review findings only. Owner-policy documents are never
proposed for factual refresh (AT-052). Skipped/failed/inconclusive evidence
states never become PASS; HARN-09 runtime can never close from
STATIC_ONLY_RUNTIME_BLOCKED evidence (§11.3 hard rule).
"""
import csv
import io
import re

import logs as logs_mod

CHECKLIST_STATUSES = (
    "CURRENT", "UPDATE_REQUIRED", "WAITING_FOR_EVIDENCE", "MISSING_EXPECTED_RUN",
    "MISSING_EXPECTED_ARTIFACT", "MISSING_DOCUMENT_TARGET", "BLOCKED",
    "OWNER_ACTION_REQUIRED", "UNMAPPED_AUDIT_DOCUMENT", "UNMAPPED_WORKFLOW",
    "WORKFLOW_PATH_RULE_DRIFT", "HISTORICAL_ONLY", "NOT_APPLICABLE")

SEVERITIES = ("P0", "P1", "P2", "P3", "NONE")
CONFIDENCES = ("DIRECT", "STRUCTURED", "LOG_DERIVED", "HEURISTIC_REVIEW", "NONE")
ACTION_MODES = ("FACTUAL_REFRESH", "APPEND_ONLY", "MANUAL_REVIEW", "OWNER_DECISION",
               "NO_CHANGE")
DISPOSITIONS = ("IN_SYNC", "UPDATES_REQUIRED", "WAITING_FOR_EVIDENCE",
                "BLOCKED_COLLECTION", "REGISTRY_INCOMPLETE")

# Owner-policy documents: never proposed for factual refresh; owner decisions
# are never closed from CI-only evidence (AT-046/AT-052).
OWNER_POLICY_DOCUMENTS = ("docs/SDD_LEDGER.md",
                          "docs/audit/OWNER-VERIFICATION-CHECKLIST.md",
                          "docs/audit/MODULE-RELEASE-GATES.md")

CANONICAL_LEDGERS = ("README.md", "docs/PROGRESS.md", "docs/MEMORY.md",
                     "docs/SDD_LEDGER.md")

RULES = [
    {"rule_id": "workflow-run-coverage", "evidence_class": "actions_runs",
     "module": "cross-cutting", "document": "reports/ACTIONS-EVIDENCE-INDEX.json",
     "section": "workflow coverage", "comparison": "run discovery vs registry applicability",
     "permitted_tier": "VERIFIED-CI (metadata only)", "emit_item": False},
    {"rule_id": "workflow-path-drift", "evidence_class": "registry",
     "module": "cross-cutting", "document": ".github/audit/workflow-registry.json",
     "section": "workflows[].path_rules", "comparison": "registry rules vs live workflow YAML",
     "permitted_tier": "N/A", "emit_item": True},
    {"rule_id": "module-registry-roots", "evidence_class": "git_tree",
     "module": "cross-cutting", "document": "docs/audit/MODULE-28-MASTER-INVENTORY.md",
     "section": "## 2. Master 28-module gap matrix",
     "comparison": "registry roots vs current Git tree", "permitted_tier": "N/A",
     "emit_item": True},
    {"rule_id": "audit-document-coverage", "evidence_class": "git_tree",
     "module": "cross-cutting", "document": ".github/audit/documentation-map.json",
     "section": "coverage", "comparison": "git ls-files vs map classification",
     "permitted_tier": "N/A", "emit_item": True},
    {"rule_id": "registry-document-targets", "evidence_class": "registry",
     "module": "cross-cutting", "document": ".github/audit/documentation-map.json",
     "section": "documents[].path", "comparison": "map targets vs tracked files",
     "permitted_tier": "N/A", "emit_item": True},
    {"rule_id": "readme-baseline", "evidence_class": "document_text",
     "module": "cross-cutting", "document": "README.md", "section": "baseline claims",
     "comparison": "cited SHAs vs code_evidence_sha", "permitted_tier": "VERIFIED-CI",
     "emit_item": True},
    {"rule_id": "progress-latest", "evidence_class": "document_text",
     "module": "cross-cutting", "document": "docs/PROGRESS.md",
     "section": "latest wave row", "comparison": "cited SHA/run vs code-carrying evidence",
     "permitted_tier": "VERIFIED-CI", "emit_item": True},
    {"rule_id": "ledger-secret-hygiene", "evidence_class": "document_text",
     "module": "cross-cutting", "document": "README.md", "section": "canonical ledgers",
     "comparison": "redaction pattern scan", "permitted_tier": "N/A", "emit_item": True},
    {"rule_id": "module-evidence-ci-run-refs", "evidence_class": "document_text+actions_runs",
     "module": "cross-cutting", "document": "docs/audit/implementation/MODULE-EVIDENCE.csv",
     "section": "ci_run column", "comparison": "cited run ids vs current evidence index",
     "permitted_tier": "VERIFIED-CI", "emit_item": True},
    {"rule_id": "harness-runtime-status", "evidence_class": "actions_runs",
     "module": "08", "document": "docs/audit/HARNESS/HARNESS-AUDIT.md",
     "section": "HARN-09 runtime status", "comparison": "STATIC_ONLY_RUNTIME_BLOCKED evidence vs audit text",
     "permitted_tier": "VERIFIED-CI (static only; runtime stays owner-blocked)",
     "emit_item": True},
    {"rule_id": "artifact-availability", "evidence_class": "actions_artifacts",
     "module": "cross-cutting", "document": "reports/ACTIONS-EVIDENCE-INDEX.json",
     "section": "artifact inventory", "comparison": "expected evidence classes vs artifacts",
     "permitted_tier": "VERIFIED-CI", "emit_item": True},
    {"rule_id": "ci-execution-tier", "evidence_class": "actions_runs",
     "module": "cross-cutting", "document": "docs/PROGRESS.md",
     "section": "code-carrying CI evidence", "comparison": "tests job executed or not",
     "permitted_tier": "VERIFIED-CI", "emit_item": True},
    {"rule_id": "composer-audit-record-only", "evidence_class": "actions_logs",
     "module": "cross-cutting", "document": "docs/PROGRESS.md",
     "section": "composer audit advisories", "comparison": "advisory count (record-only)",
     "permitted_tier": "N/A (owner triage)", "emit_item": True},
    {"rule_id": "schema-parity-evidence", "evidence_class": "actions_runs",
     "module": "cross-cutting", "document": "docs/audit/SCHEMA-CONTRACT-MATRIX/VALIDATION-REPORT.md",
     "section": "parity", "comparison": "engine outcomes vs parity result",
     "permitted_tier": "VERIFIED-CI", "emit_item": True},
    {"rule_id": "owner-gates-open", "evidence_class": "document_text",
     "module": "cross-cutting", "document": "docs/SDD_LEDGER.md",
     "section": "owner decision register", "comparison": "OPEN owner decisions stay owner-controlled",
     "permitted_tier": "TBD (owner)", "emit_item": True},
    {"rule_id": "production-verification-open", "evidence_class": "document_text",
     "module": "cross-cutting", "document": "docs/audit/OWNER-VERIFICATION-CHECKLIST.md",
     "section": "Sections B–D", "comparison": "PV register stays owner-side",
     "permitted_tier": "MANUAL-REQUIRED", "emit_item": True},
]


def _result(rule, status, severity, confidence, action_mode, explanation,
            evidence_refs=None, document=None, section=None):
    return {
        "rule_id": rule["rule_id"],
        "status": status,
        "severity": severity,
        "confidence": confidence,
        "action_mode": action_mode,
        "module": rule["module"],
        "document": document or rule["document"],
        "section": section or rule["section"],
        "explanation": explanation,
        "evidence_refs": evidence_refs or [],
    }


def _item(rule, finding, status, severity, confidence, action_mode,
          owner_approval_required, proposed_change, current_value=None,
          evidence_value=None, document=None, section=None, module_id=None):
    return {
        "rule_id": rule["rule_id"],
        "document": document or rule["document"],
        "section": section or rule["section"],
        "module_id": module_id or ("cross-cutting" if rule["module"] == "cross-cutting" else rule["module"]),
        "finding": finding,
        "current_value": current_value,
        "evidence_value": evidence_value,
        "evidence_refs": [],
        "status": status,
        "severity": severity,
        "confidence": confidence,
        "action_mode": action_mode,
        "owner_approval_required": owner_approval_required,
        "proposed_change": proposed_change,
    }


def _doc(ctx, path):
    return ctx.get("doc_contents", {}).get(path)


def _current_run_ids(ctx):
    return {r["run_id"] for r in ctx["evidence"]["runs"]}


def run_comparator(ctx):
    results, items = [], []
    ev = ctx["evidence"]
    rv = ctx["registry_validation"]
    rules = {r["rule_id"]: r for r in RULES}

    # 1. workflow-run-coverage -------------------------------------------------
    rule = rules["workflow-run-coverage"]
    if ev.get("collection_error"):
        results.append(_result(rule, "BLOCKED", "P1", "DIRECT", "MANUAL_REVIEW",
                               "Actions API collection failed (%s) — no complete evidence; "
                               "disposition BLOCKED_COLLECTION." % ev["collection_error"].get("category")))
    elif ev.get("waiting_for"):
        results.append(_result(rule, "WAITING_FOR_EVIDENCE", "P3", "DIRECT", "NO_CHANGE",
                               "Expected workflows still queued/in progress: %s — a later "
                               "source-workflow completion triggers another synchronizer run." %
                               ", ".join(ev["waiting_for"])))
    elif ev.get("missing_expected"):
        results.append(_result(rule, "MISSING_EXPECTED_RUN", "P2", "DIRECT", "MANUAL_REVIEW",
                               "Applicable workflows with no run for the code-evidence SHA: %s "
                               "(path rules required them)." % ", ".join(ev["missing_expected"])))
    else:
        results.append(_result(rule, "CURRENT", "NONE", "DIRECT", "NO_CHANGE",
                               "Every applicable expected workflow has a terminal run for the "
                               "code-evidence SHA; collection completed."))

    # 2. workflow-path-drift -----------------------------------------------------
    rule = rules["workflow-path-drift"]
    drift = [f for f in rv.get("workflow_findings", [])
             if f["type"] in ("WORKFLOW_PATH_RULE_DRIFT", "WORKFLOW_NAME_DRIFT",
                             "WORKFLOW_FILE_MISSING", "WORKFLOW_YAML_UNPARSEABLE")]
    if drift:
        results.append(_result(rule, "WORKFLOW_PATH_RULE_DRIFT", "P2", "STRUCTURED",
                               "MANUAL_REVIEW",
                               "Workflow registry disagrees with the live workflow YAML: %s" %
                               "; ".join("%s(%s)" % (f["type"], f.get("workflow", f.get("detail", "")))
                                         for f in drift)))
        items.append(_item(rule, "workflow registry drift", "WORKFLOW_PATH_RULE_DRIFT",
                           "P2", "STRUCTURED", "MANUAL_REVIEW", False,
                           "Reconcile .github/audit/workflow-registry.json with the live "
                           "workflow YAML (names and push path filters must agree).",
                           evidence_value="; ".join(sorted({f["type"] for f in drift}))))
    else:
        results.append(_result(rule, "CURRENT", "NONE", "STRUCTURED", "NO_CHANGE",
                               "Workflow registry names and path rules agree with the live "
                               "workflow YAML files."))

    # 3. module-registry-roots ---------------------------------------------------
    rule = rules["module-registry-roots"]
    mfindings = rv.get("module_findings", [])
    rootless = [m for m in ctx["module_registry"].get("modules", []) if not m.get("roots")]
    if mfindings:
        results.append(_result(rule, "UPDATE_REQUIRED", "P2", "STRUCTURED",
                               "FACTUAL_REFRESH",
                               "Module registry root/status drift vs the current Git tree: %s" %
                               "; ".join("%s:%s" % (f.get("module"), f["type"]) for f in mfindings)))
        items.append(_item(rule, "module registry root drift", "UPDATE_REQUIRED", "P2",
                           "STRUCTURED", "FACTUAL_REFRESH", False,
                           "Refresh the registry roots from the current tree and re-run the "
                           "read-only discovery; never silently count cross-cutting "
                           "primitives as module implementations.",
                           evidence_value="; ".join(sorted({f["type"] for f in mfindings}))))
    else:
        results.append(_result(rule, "CURRENT", "NONE", "STRUCTURED", "NO_CHANGE",
                               "28-module registry: %d rooted domains verified on disk; "
                               "%d rootless domains remain NO MODULE ROOT FOUND — no "
                               "completion inferred for rootless domains (AT-048)." %
                               (len(ctx["module_registry"].get("modules", [])) - len(rootless),
                                len(rootless))))

    # 4. audit-document-coverage ---------------------------------------------------
    rule = rules["audit-document-coverage"]
    unmapped = rv.get("coverage", {}).get("unmapped", [])
    if unmapped:
        results.append(_result(rule, "UNMAPPED_AUDIT_DOCUMENT", "P2", "STRUCTURED",
                               "MANUAL_REVIEW",
                               "Tracked audit documents with no classification rule: %s" %
                               ", ".join(unmapped)))
        items.append(_item(rule, "unmapped audit documents", "UNMAPPED_AUDIT_DOCUMENT",
                           "P2", "STRUCTURED", "MANUAL_REVIEW", False,
                           "Add explicit entries or glob rules to the documentation map; "
                           "unmapped documents cannot be silently ignored.",
                           current_value=", ".join(unmapped)))
    else:
        classified = rv.get("coverage", {}).get("classifications", {})
        results.append(_result(rule, "CURRENT", "NONE", "STRUCTURED", "NO_CHANGE",
                               "Every tracked file under the coverage roots is classified "
                               "exactly once (%d files)." % len(classified)))

    # 5. registry-document-targets ---------------------------------------------------
    rule = rules["registry-document-targets"]
    missing_docs = rv.get("missing_documents", [])
    if missing_docs:
        results.append(_result(rule, "MISSING_DOCUMENT_TARGET", "P2", "STRUCTURED",
                               "MANUAL_REVIEW",
                               "Documentation map references nonexistent tracked documents: %s" %
                               ", ".join(f.get("path", "") for f in missing_docs)))
        items.append(_item(rule, "map references a nonexistent document",
                           "MISSING_DOCUMENT_TARGET", "P2", "STRUCTURED", "MANUAL_REVIEW",
                           False, "Remove the stale explicit entry or restore the document.",
                           current_value=", ".join(f.get("path", "") for f in missing_docs)))
    else:
        results.append(_result(rule, "CURRENT", "NONE", "STRUCTURED", "NO_CHANGE",
                               "Every explicit documentation-map target is a tracked file."))

    # 6. readme-baseline ------------------------------------------------------------
    rule = rules["readme-baseline"]
    text = _doc(ctx, "README.md")
    if text is None:
        results.append(_result(rule, "NOT_APPLICABLE", "NONE", "DIRECT", "NO_CHANGE",
                               "README.md content not loaded in this pass."))
    else:
        sha = ctx["code_evidence_sha"]
        found = set(re.findall(r"\b[0-9a-f]{40}\b", text)) | \
                set(re.findall(r"\b[0-9a-f]{7,12}\b", text))
        if sha in found or sha[:7] in found or sha[:12] in found:
            results.append(_result(rule, "CURRENT", "NONE", "DIRECT", "NO_CHANGE",
                                   "README baseline cites the current code-evidence SHA %s." % sha[:12]))
        elif found:
            results.append(_result(rule, "UPDATE_REQUIRED", "P3", "DIRECT", "FACTUAL_REFRESH",
                                   "README cites a stale baseline SHA; the current "
                                   "code-evidence SHA is %s." % sha[:12]))
            items.append(_item(rule, "README baseline SHA is stale", "UPDATE_REQUIRED",
                               "P3", "DIRECT", "FACTUAL_REFRESH", False,
                               "Update the README baseline to the latest code-carrying "
                               "SHA and its green CI run; never cite a docs-only run as "
                               "code-test evidence.",
                               current_value=sorted(found)[0][:12],
                               evidence_value=sha[:12], document="README.md"))
        else:
            results.append(_result(rule, "NOT_APPLICABLE", "NONE", "DIRECT", "NO_CHANGE",
                                   "No baseline SHA claims found in README."))

    # 7. progress-latest -----------------------------------------------------------
    rule = rules["progress-latest"]
    text = _doc(ctx, "docs/PROGRESS.md")
    if text is None:
        results.append(_result(rule, "NOT_APPLICABLE", "NONE", "DIRECT", "NO_CHANGE",
                               "docs/PROGRESS.md content not loaded in this pass."))
    else:
        sha = ctx["code_evidence_sha"]
        if sha in text or sha[:7] in text or sha[:12] in text:
            results.append(_result(rule, "CURRENT", "NONE", "DIRECT", "NO_CHANGE",
                                   "The latest progress row cites the code-evidence SHA."))
        else:
            run_ids = ", ".join(str(r) for r in sorted(_current_run_ids(ctx))[:5])
            results.append(_result(rule, "UPDATE_REQUIRED", "P3", "DIRECT", "APPEND_ONLY",
                                   "No progress row cites the current code-evidence SHA %s." % sha[:12]))
            items.append(_item(rule, "progress row missing the code-carrying evidence",
                               "UPDATE_REQUIRED", "P3", "DIRECT", "APPEND_ONLY", False,
                               "Append a new progress row citing the code-evidence SHA and "
                               "its green run IDs; preserve prior rows as history (never "
                               "overwrite). A docs-only CI no-op is not new test evidence.",
                               evidence_value="code_evidence_sha=%s; run_ids=%s" % (sha, run_ids),
                               document="docs/PROGRESS.md"))

    # 8. ledger-secret-hygiene --------------------------------------------------------
    rule = rules["ledger-secret-hygiene"]
    hits = []
    for path in CANONICAL_LEDGERS:
        text = _doc(ctx, path)
        if text is None:
            continue
        _, counts = logs_mod.redact(text)
        if sum(counts.values()):
            hits.append((path, counts))
    if hits:
        described = "; ".join("%s: %s" % (p, ", ".join(sorted(c))) for p, c in hits)
        results.append(_result(rule, "OWNER_ACTION_REQUIRED", "P2", "HEURISTIC_REVIEW",
                               "MANUAL_REVIEW",
                               "Secret-shaped patterns detected in committed documentation "
                               "(counts by class — values never reproduced): %s. Manual "
                               "review required; redaction is defense-in-depth." % described))
        items.append(_item(rule, "secret-shaped pattern in committed documentation",
                           "OWNER_ACTION_REQUIRED", "P2", "HEURISTIC_REVIEW", "MANUAL_REVIEW",
                           True, "Manually review the flagged documents; if any value is a "
                           "real credential, rotate it and purge per policy. Heuristic "
                           "match does not prove a real secret.",
                           current_value=described.replace("ghp", "[class]")))
    else:
        results.append(_result(rule, "CURRENT", "NONE", "HEURISTIC_REVIEW", "NO_CHANGE",
                               "No secret-shaped patterns found in the canonical ledgers."))

    # 9. module-evidence-ci-run-refs ----------------------------------------------------
    rule = rules["module-evidence-ci-run-refs"]
    text = _doc(ctx, "docs/audit/implementation/MODULE-EVIDENCE.csv")
    if text is None:
        results.append(_result(rule, "NOT_APPLICABLE", "NONE", "DIRECT", "NO_CHANGE",
                               "MODULE-EVIDENCE.csv content not loaded in this pass."))
    else:
        rows = list(csv.DictReader(io.StringIO(text)))
        norm_rows = []
        for row in rows:
            low = {k.strip().lower(): (v or "").strip() for k, v in row.items() if k}
            module = low.get("module", low.get("module root", "?"))
            tier = low.get("tier", low.get("evidence tier", low.get("evidence_tier", "")))
            ci_run = low.get("ci_run", low.get("ci run", low.get("ci run id", "")))
            norm_rows.append((module, tier, ci_run))
        current = _current_run_ids(ctx)
        bad, historical, current_rows = [], [], []
        for module, tier, ci_run in norm_rows:
            if tier and "VERIFIED-CI" in tier.upper() and not ci_run:
                bad.append((module, tier, ci_run))
            elif ci_run and ci_run.isdigit() and int(ci_run) in current:
                current_rows.append((module, tier, ci_run))
            elif ci_run:
                historical.append((module, tier, ci_run))
        if bad:
            status, severity = "UPDATE_REQUIRED", "P2"
            results.append(_result(rule, status, severity, "STRUCTURED", "FACTUAL_REFRESH",
                                   "MODULE-EVIDENCE rows claiming VERIFIED-CI without a ci_run "
                                   "citation: %s" % ", ".join(m for m, _, _ in bad)))
            for module, tier, _ in bad:
                items.append(_item(rule, "VERIFIED-CI row without ci_run: %s" % module,
                                   "UPDATE_REQUIRED", "P2", "STRUCTURED", "FACTUAL_REFRESH",
                                   False, "Fill the row's ci_run with the exact code-carrying "
                                   "green run ID that executed the cited test lane.",
                                   current_value="", evidence_value=", ".join(str(r) for r in sorted(current)),
                                   document="docs/audit/implementation/MODULE-EVIDENCE.csv",
                                   section="row %s" % module))
        elif norm_rows:
            results.append(_result(rule, "CURRENT", "NONE", "STRUCTURED", "NO_CHANGE",
                                   "MODULE-EVIDENCE rows carry ci_run citations; rows citing "
                                   "earlier code-carrying runs stay historical."))
        else:
            results.append(_result(rule, "NOT_APPLICABLE", "NONE", "DIRECT", "NO_CHANGE",
                                   "MODULE-EVIDENCE.csv has no rows."))
        for module, tier, ci_run in historical:
            items.append(_item(rule, "row cites run %s from an earlier code-carrying commit"
                               % ci_run, "HISTORICAL_ONLY", "P3", "STRUCTURED",
                               "APPEND_ONLY", False,
                               "Preserve the historical row; append an evidence refresh "
                               "citing the current code-carrying run without overwriting.",
                               current_value=ci_run,
                               evidence_value=", ".join(str(r) for r in sorted(current)),
                               document="docs/audit/implementation/MODULE-EVIDENCE.csv",
                               section="row %s" % module))

    # 10. harness-runtime-status ------------------------------------------------------
    rule = rules["harness-runtime-status"]
    hm = ev.get("metrics", {}).get("harness-harn09")
    audit_text = _doc(ctx, "docs/audit/HARNESS/HARNESS-AUDIT.md")
    if not hm:
        results.append(_result(rule, "NOT_APPLICABLE", "NONE", "DIRECT", "NO_CHANGE",
                               "No HARN-09 run in the evidence index for this SHA."))
    else:
        m = hm.get("metrics", {})
        disposition = m.get("disposition", "UNKNOWN")
        if disposition == "STATIC_ONLY_RUNTIME_BLOCKED":
            if audit_text is None:
                results.append(_result(rule, "WAITING_FOR_EVIDENCE", "P3", "DIRECT",
                                       "NO_CHANGE", "HARNESS-AUDIT.md content not loaded."))
            elif re.search(r"runtime[^.\n]{0,120}\bCLOSED\b", audit_text, re.I | re.M):
                results.append(_result(rule, "UPDATE_REQUIRED", "P0", "STRUCTURED",
                                       "OWNER_DECISION",
                                       "Evidence is STATIC_ONLY_RUNTIME_BLOCKED (static PASS, "
                                       "registry denied, live matrix BLOCKED) but the audit "
                                       "document claims HARN-09 runtime CLOSED — §11.3 hard "
                                       "rule violated; only owner-side evidence may close "
                                       "HARN-09 runtime."))
                items.append(_item(rule, "audit claims HARN-09 runtime CLOSED against "
                                   "blocked evidence", "UPDATE_REQUIRED", "P0",
                                   "STRUCTURED", "OWNER_DECISION", True,
                                   "Restore the OPEN/blocked HARN-09 runtime language "
                                   "(STATIC_ONLY_RUNTIME_BLOCKED); closure requires the "
                                   "owner-side registry access and runbook §5 evidence pack.",
                                   current_value="runtime CLOSED",
                                   evidence_value="STATIC_ONLY_RUNTIME_BLOCKED"))
            else:
                results.append(_result(rule, "CURRENT", "NONE", "STRUCTURED", "NO_CHANGE",
                                       "Evidence is STATIC_ONLY_RUNTIME_BLOCKED and the audit "
                                       "document keeps HARN-09 runtime OPEN/blocked — the "
                                       "release gate stays OPEN (harness release_gate=%s, "
                                       "HARN-11 classifier=%s)." %
                                       (m.get("release_gate"), m.get("h11_classifier"))))
        elif disposition == "RUNTIME_EVIDENCE":
            results.append(_result(rule, "CURRENT", "NONE", "STRUCTURED", "NO_CHANGE",
                                   "HARN-09 live matrix EXECUTED on this code-evidence SHA; "
                                   "runtime evidence exists and the audit document may cite "
                                   "it."))
        elif disposition == "STATIC_FAIL":
            results.append(_result(rule, "UPDATE_REQUIRED", "P1", "STRUCTURED",
                                   "FACTUAL_REFRESH",
                                   "HARN-09 static contract FAILED — the audit document must "
                                   "record the failing run."))
            items.append(_item(rule, "static contract failure not yet recorded",
                               "UPDATE_REQUIRED", "P1", "STRUCTURED", "FACTUAL_REFRESH",
                               False, "Append the failing static-contract run to "
                               "HARNESS-AUDIT.md (append-only).",
                               evidence_value="static FAIL"))
        else:
            results.append(_result(rule, "WAITING_FOR_EVIDENCE", "P3", "LOG_DERIVED",
                                   "NO_CHANGE",
                                   "HARN-09 disposition indeterminate from the available "
                                   "log evidence (%s)." % disposition))

    # 11. artifact-availability ------------------------------------------------------
    rule = rules["artifact-availability"]
    wf_by_id = {w.get("id"): w for w in ctx.get("workflow_registry", {}).get("workflows", [])}
    missing_art = []
    for rec in ev.get("runs", []):
        entry = wf_by_id.get(rec.get("workflow_id"), {})
        classes = entry.get("evidence_classes", []) or []
        if not any("artifact" in c for c in classes):
            continue
        if not rec.get("artifacts"):
            missing_art.append((rec.get("workflow_id"), rec.get("run_id")))
    if missing_art:
        results.append(_result(rule, "MISSING_EXPECTED_ARTIFACT", "P2", "STRUCTURED",
                               "MANUAL_REVIEW",
                               "Runs whose evidence classes require artifacts but none were "
                               "collected: %s" % ", ".join("%s run %s" % t for t in missing_art)))
        items.append(_item(rule, "expected evidence artifact absent", "MISSING_EXPECTED_ARTIFACT",
                           "P2", "STRUCTURED", "MANUAL_REVIEW", False,
                           "Inspect the run's artifact list — absent, expired or "
                           "unreachable evidence never converts to PASS.",
                           current_value=", ".join("%s run %s" % t for t in missing_art)))
    else:
        results.append(_result(rule, "CURRENT", "NONE", "STRUCTURED", "NO_CHANGE",
                               "All artifact-producing workflows in the evidence index "
                               "delivered collectable artifacts."))

    # 12. ci-execution-tier ---------------------------------------------------------
    rule = rules["ci-execution-tier"]
    ci_job = ev.get("ci_tests_job") or {}
    if ci_job.get("conclusion") == "success" and not ci_job.get("missing_steps"):
        results.append(_result(rule, "CURRENT", "NONE", "STRUCTURED", "NO_CHANGE",
                               "The code-carrying CI run executed the tests job and its "
                               "required steps — VERIFIED-CI evidence tier is citable "
                               "(not production verification)."))
    else:
        missing = ci_job.get("missing_steps") or []
        conclusion = ci_job.get("conclusion")
        results.append(_result(rule, "BLOCKED", "P1", "STRUCTURED", "MANUAL_REVIEW",
                               "The code-carrying CI run did not execute the tests job "
                               "(conclusion=%s, missing_steps=%s) — no VERIFIED-CI citation "
                               "may be based on it; a workflow-level success is not job "
                               "success." % (conclusion, missing)))
        items.append(_item(rule, "code-carrying CI without executed tests job",
                           "BLOCKED", "P1", "STRUCTURED", "MANUAL_REVIEW", False,
                           "Record the skipped/blocked tests job explicitly; do not cite "
                           "this run as code-test evidence.",
                           current_value="conclusion=%s" % conclusion,
                           evidence_value="tests job executed"))

    # 13. composer-audit-record-only -------------------------------------------------
    rule = rules["composer-audit-record-only"]
    ci_metrics = ev.get("metrics", {}).get("engineering-ci", {}).get("metrics", {})
    advisories = ci_metrics.get("composer_audit_advisories")
    if advisories is None:
        results.append(_result(rule, "NOT_APPLICABLE", "NONE", "LOG_DERIVED", "NO_CHANGE",
                               "No composer-audit line found in the collected logs."))
    elif advisories == 0:
        results.append(_result(rule, "CURRENT", "NONE", "LOG_DERIVED", "NO_CHANGE",
                               "composer audit reported no advisories (record-only lane)."))
    else:
        results.append(_result(rule, "OWNER_ACTION_REQUIRED", "P2", "LOG_DERIVED",
                               "OWNER_DECISION",
                               "composer audit reports %d advisories — record-only advisory "
                               "evidence: triage is an owner security decision, deliberately "
                               "NOT release-blocking per the workflow design." % advisories))
        items.append(_item(rule, "composer audit advisories pending owner triage",
                           "OWNER_ACTION_REQUIRED", "P2", "LOG_DERIVED", "OWNER_DECISION",
                           True, "Owner security triage of the recorded advisories; the "
                           "engineering job result must not be re-interpreted as a failure "
                           "of this record-only lane.",
                           current_value="%s advisories" % advisories))

    # 14. schema-parity-evidence -------------------------------------------------------
    rule = rules["schema-parity-evidence"]
    sm = ev.get("metrics", {}).get("schema-contract-matrix")
    if not sm:
        results.append(_result(rule, "NOT_APPLICABLE", "NONE", "DIRECT", "NO_CHANGE",
                               "No Schema Contract Matrix run in the evidence index."))
    else:
        m = sm.get("metrics", {})
        parity = m.get("parity")
        if parity == "PASS":
            results.append(_result(rule, "CURRENT", "NONE", "LOG_DERIVED", "NO_CHANGE",
                                   "MySQL and MariaDB contracts PASS with parity PASS "
                                   "(migrations=%s)." % m.get("migrations_count")))
        elif parity == "FAIL":
            results.append(_result(rule, "UPDATE_REQUIRED", "P1", "LOG_DERIVED",
                                   "APPEND_ONLY",
                                   "Schema parity FAIL (mysql=%s, mariadb=%s) — both engine "
                                   "outcomes recorded; report the failing schema path." %
                                   (m.get("mysql_contract"), m.get("mariadb_contract"))))
            items.append(_item(rule, "schema parity failure not yet recorded",
                               "UPDATE_REQUIRED", "P1", "LOG_DERIVED", "APPEND_ONLY", False,
                               "Append the failing matrix run and the exact failing schema "
                               "path to the validation report; parity failure is never "
                               "softened.",
                               current_value="parity %s" % parity,
                               evidence_value="mysql=%s mariadb=%s" %
                               (m.get("mysql_contract"), m.get("mariadb_contract")),
                               document="docs/audit/SCHEMA-CONTRACT-MATRIX/VALIDATION-REPORT.md"))
        else:
            results.append(_result(rule, "WAITING_FOR_EVIDENCE", "P3", "LOG_DERIVED",
                                   "NO_CHANGE",
                                   "Schema parity not derivable from the collected logs."))

    # 15. owner-gates-open --------------------------------------------------------------
    rule = rules["owner-gates-open"]
    text = _doc(ctx, "docs/SDD_LEDGER.md")
    if text is None:
        results.append(_result(rule, "NOT_APPLICABLE", "NONE", "DIRECT", "NO_CHANGE",
                               "SDD ledger content not loaded in this pass."))
    else:
        open_rows = [l.strip()[:160] for l in text.splitlines()
                     if re.search(r"\bOPEN\b", l) and
                     re.search(r"\b(DEC-|owner|decision|gate)\b", l, re.I)]
        if open_rows:
            results.append(_result(rule, "OWNER_ACTION_REQUIRED", "P1", "HEURISTIC_REVIEW",
                                   "OWNER_DECISION",
                                   "%d owner decision rows remain OPEN in the SDD ledger — "
                                   "green CI never closes them (AT-046)." % len(open_rows)))
            items.append(_item(rule, "owner decisions remain OPEN", "OWNER_ACTION_REQUIRED",
                               "P1", "HEURISTIC_REVIEW", "OWNER_DECISION", True,
                               "Owner decision required; CI-only evidence may not close "
                               "these rows. Heuristic text scan — manual verification of "
                               "the register is the authority.",
                               current_value="%d OPEN rows" % len(open_rows),
                               document="docs/SDD_LEDGER.md"))
        else:
            results.append(_result(rule, "CURRENT", "NONE", "HEURISTIC_REVIEW", "NO_CHANGE",
                                   "No OPEN owner-decision rows detected by the heuristic "
                                   "scan (manual verification remains authoritative)."))

    # 16. production-verification-open ------------------------------------------------
    rule = rules["production-verification-open"]
    text = _doc(ctx, "docs/audit/OWNER-VERIFICATION-CHECKLIST.md")
    if text is None:
        results.append(_result(rule, "NOT_APPLICABLE", "NONE", "DIRECT", "NO_CHANGE",
                               "Owner verification checklist content not loaded in this pass."))
    else:
        open_rows = [l.strip()[:160] for l in text.splitlines()
                     if re.search(r"\bPV-\d+\b", l) and re.search(r"\bOPEN\b", l)]
        if open_rows:
            results.append(_result(rule, "OWNER_ACTION_REQUIRED", "P1", "HEURISTIC_REVIEW",
                                   "OWNER_DECISION",
                                   "%d production-verification rows remain OPEN — staging "
                                   "and production exercise is owner-side and never closed "
                                   "from CI (AT-047)." % len(open_rows)))
            items.append(_item(rule, "production verification rows remain OPEN",
                               "OWNER_ACTION_REQUIRED", "P1", "HEURISTIC_REVIEW",
                               "OWNER_DECISION", True,
                               "Owner sandbox/staging/production exercise required; mock-"
                               "based green tests are reported separately and never close "
                               "these rows.",
                               current_value="%d OPEN PV rows" % len(open_rows)))
        else:
            results.append(_result(rule, "CURRENT", "NONE", "HEURISTIC_REVIEW", "NO_CHANGE",
                                   "No OPEN production-verification rows detected by the "
                                   "heuristic scan (manual verification remains "
                                   "authoritative)."))

    # ---------------------------------------------------------------- disposition
    if ev.get("collection_error"):
        disposition = "BLOCKED_COLLECTION"
    elif (rv.get("workflow_findings") or rv.get("missing_documents") or
          rv.get("coverage", {}).get("unmapped")):
        disposition = "REGISTRY_INCOMPLETE"
    elif ev.get("waiting_for") or ev.get("missing_expected"):
        disposition = "WAITING_FOR_EVIDENCE"
    elif any(r["status"] in ("UPDATE_REQUIRED", "OWNER_ACTION_REQUIRED", "UNMAPPED_AUDIT_DOCUMENT",
                             "UNMAPPED_WORKFLOW", "WORKFLOW_PATH_RULE_DRIFT",
                             "MISSING_EXPECTED_ARTIFACT", "MISSING_DOCUMENT_TARGET",
                             "BLOCKED")
             for r in results):
        disposition = "UPDATES_REQUIRED"
    else:
        disposition = "IN_SYNC"

    summary = {
        "rules_evaluated": len(RULES),
        "results_by_status": _counts(results, "status"),
        "items": len(items),
        "owner_action_required": sum(1 for r in results
                                     if r["status"] == "OWNER_ACTION_REQUIRED"),
    }
    return {"disposition": disposition, "results": results, "update_items": items,
            "summary": summary}


def _counts(seq, key):
    out = {}
    for entry in seq:
        out[entry[key]] = out.get(entry[key], 0) + 1
    return out
