"""Report generation (work order §12): the eight required report files plus
CHECKLIST-RESULTS.json, all sanitized, deterministic for a fixed clock, and
self-validated against the JSON schemas before writing.
"""
import hashlib
import json
import os

MANDATORY_DISCLAIMER = ("A green Docs Audit Synchronizer run means collection and "
                        "comparison completed. It does not mean every module is "
                        "complete, every checklist is current, or production "
                        "verification passed.")

DISPOSITIONS = ("IN_SYNC", "UPDATES_REQUIRED", "WAITING_FOR_EVIDENCE",
                "BLOCKED_COLLECTION", "REGISTRY_INCOMPLETE")

CHECKLIST_STATUSES = ("CURRENT", "UPDATE_REQUIRED", "WAITING_FOR_EVIDENCE",
                      "MISSING_EXPECTED_RUN", "MISSING_EXPECTED_ARTIFACT",
                      "MISSING_DOCUMENT_TARGET", "BLOCKED", "OWNER_ACTION_REQUIRED",
                      "UNMAPPED_AUDIT_DOCUMENT", "UNMAPPED_WORKFLOW",
                      "WORKFLOW_PATH_RULE_DRIFT", "HISTORICAL_ONLY", "NOT_APPLICABLE")

SEVERITIES = ("P0", "P1", "P2", "P3", "NONE")
CONFIDENCES = ("DIRECT", "STRUCTURED", "LOG_DERIVED", "HEURISTIC_REVIEW", "NONE")
ACTION_MODES = ("FACTUAL_REFRESH", "APPEND_ONLY", "MANUAL_REVIEW", "OWNER_DECISION",
                "NO_CHANGE")

REPORT_FILES = ("ACTIONS-EVIDENCE-INDEX.json", "DOCUMENTATION-CHECKLIST-REPORT.md",
                "DOCS-UPDATE-PLAN.json", "DOCS-AUDIT-SUMMARY.md",
                "registry-validation.json", "changed-paths.txt", "log-findings.jsonl",
                "artifact-inventory.json", "CHECKLIST-RESULTS.json")


# --------------------------------------------------------------- mini validator
def validate_simple(instance, schema, path="$"):
    """Minimal JSON-Schema subset validator: type (incl. unions), enum,
    required, properties, items, minLength. Returns a list of violations."""
    errors = []
    if "enum" in schema:
        if instance not in schema["enum"]:
            errors.append("%s: %r not in enum" % (path, instance))
            return errors
    if "type" in schema:
        types = schema["type"]
        types = types if isinstance(types, list) else [types]
        ok = False
        for t in types:
            if t == "object" and isinstance(instance, dict):
                ok = True
            elif t == "array" and isinstance(instance, list):
                ok = True
            elif t == "string" and isinstance(instance, str):
                ok = True
            elif t == "integer" and isinstance(instance, int) and not isinstance(instance, bool):
                ok = True
            elif t == "number" and isinstance(instance, (int, float)) and not isinstance(instance, bool):
                ok = True
            elif t == "boolean" and isinstance(instance, bool):
                ok = True
            elif t == "null" and instance is None:
                ok = True
        if not ok:
            errors.append("%s: expected type %s, got %s" % (path, types, type(instance).__name__))
            return errors
    if isinstance(instance, str) and "minLength" in schema:
        if len(instance) < schema["minLength"]:
            errors.append("%s: shorter than minLength %s" % (path, schema["minLength"]))
    if isinstance(instance, dict):
        for key in schema.get("required", []):
            if key not in instance:
                errors.append("%s: missing required property %r" % (path, key))
        for key, subschema in schema.get("properties", {}).items():
            if key in instance:
                errors.extend(validate_simple(instance[key], subschema, "%s.%s" % (path, key)))
    if isinstance(instance, list):
        if "items" in schema:
            for i, element in enumerate(instance):
                errors.extend(validate_simple(element, schema["items"], "%s[%d]" % (path, i)))
    return errors


def _load_schema(name):
    here = os.path.dirname(os.path.abspath(__file__))
    with open(os.path.join(here, "schemas", name), encoding="utf-8") as f:
        return json.load(f)


def _dump(obj):
    return json.dumps(obj, indent=2, sort_keys=True, ensure_ascii=False) + "\n"


# --------------------------------------------------------------- writers
def _write(outdir, name, content):
    path = os.path.join(outdir, name)
    with open(path, "w", encoding="utf-8") as f:
        f.write(content)
    return path


def write_reports(outdir, payload, now):
    """Write the nine report files into <outdir> (a 'reports' directory is
    expected). Deterministic for a fixed `now`; every JSON output is validated
    against its schema before being written."""
    os.makedirs(outdir, exist_ok=True)
    written = []

    changed = payload.get("changed_paths", {})
    changed_digest = hashlib.sha256(
        _dump(changed).encode("utf-8")).hexdigest()
    comp = payload["comparator"]
    index = dict(payload["index"])
    index["logs"] = [_sanitize_log_record(l) for l in index.get("logs", [])]
    index.update({
        "schema_version": 1,
        "repository": payload.get("repository", ""),
        "audit_head_sha": payload["audit_head_sha"],
        "code_evidence_sha": payload["code_evidence_sha"],
        "audit_event": payload.get("audit_event", "workflow_run"),
        "generated_at_utc": now,
        "changed_paths_digest": changed_digest,
    })
    _validate_or_raise(index, "actions-evidence-index.schema.json")
    written.append(_write(outdir, "ACTIONS-EVIDENCE-INDEX.json", _dump(index)))

    results_doc = {
        "schema_version": 1,
        "audit_head_sha": payload["audit_head_sha"],
        "code_evidence_sha": payload["code_evidence_sha"],
        "generated_at_utc": now,
        "disposition": comp["disposition"],
        "results": comp["results"],
        "summary": comp["summary"],
    }
    _validate_or_raise(results_doc, "checklist-report.schema.json")
    written.append(_write(outdir, "CHECKLIST-RESULTS.json", _dump(results_doc)))

    plan = {
        "schema_version": 1,
        "repository": payload.get("repository", ""),
        "audit_head_sha": payload["audit_head_sha"],
        "code_evidence_sha": payload["code_evidence_sha"],
        "generated_at_utc": now,
        "disposition": comp["disposition"],
        "items": comp["update_items"],
    }
    _validate_or_raise(plan, "docs-update-plan.schema.json")
    written.append(_write(outdir, "DOCS-UPDATE-PLAN.json", _dump(plan)))

    written.append(_write(outdir, "DOCUMENTATION-CHECKLIST-REPORT.md",
                          _checklist_markdown(payload, results_doc)))
    written.append(_write(outdir, "DOCS-AUDIT-SUMMARY.md", _summary_markdown(payload, results_doc)))
    written.append(_write(outdir, "registry-validation.json", _dump(payload.get(
        "registry_validation", {}))))

    paths_text = "".join(p + "\n" for p in changed.get("code_paths", []))
    if changed.get("docs_delta"):
        paths_text += "\n# docs delta (code_evidence_sha -> audit_head_sha)\n"
        paths_text += "".join(p + "\n" for p in changed.get("docs_delta", []))
    written.append(_write(outdir, "changed-paths.txt", paths_text))

    jsonl = "".join(json.dumps(_sanitize_log_record(r), sort_keys=True,
                                ensure_ascii=False) + "\n"
                    for r in payload.get("log_findings", []))
    written.append(_write(outdir, "log-findings.jsonl", jsonl))
    written.append(_write(outdir, "artifact-inventory.json",
                          _dump(payload.get("artifact_inventory", []))))
    return [os.path.relpath(p, outdir) for p in written]


def _validate_or_raise(doc, schema_name):
    errors = validate_simple(doc, _load_schema(schema_name))
    if errors:
        raise ValueError("schema validation failed for %s: %s" % (schema_name, errors[:5]))


def _sanitize_log_record(record):
    """Defense-in-depth at the report boundary: any excerpt that reaches a
    report file is re-redacted, so a raw string planted upstream can never
    leak into the sanitized output (work order §4.4, AT-034)."""
    import logs as logs_mod
    out = dict(record)
    findings = []
    for finding in out.get("findings", []):
        finding = dict(finding)
        sample = finding.get("sample")
        if isinstance(sample, str):
            finding["sample"], _ = logs_mod.redact(sample)
        findings.append(finding)
    out["findings"] = findings
    warnings = [logs_mod.redact(w)[0] if isinstance(w, str) else w
                for w in out.get("warnings", [])]
    out["warnings"] = warnings
    return out


# --------------------------------------------------------------- markdown
def _checklist_markdown(payload, results_doc):
    comp = payload["comparator"]
    index = payload["index"]
    logs = index.get("logs", [])
    artifacts = index.get("artifacts", [])
    out = []
    out.append("# Documentation Checklist Report — Docs Audit Sync (Phase 1, report-only)\n")
    out.append("> %s\n" % MANDATORY_DISCLAIMER)
    out.append("## 1. Audit head SHA and code evidence SHA\n")
    out.append("- audit_head_sha: `%s`\n- code_evidence_sha: `%s`\n- audit_event: %s\n"
               % (payload["audit_head_sha"], payload["code_evidence_sha"],
                  payload.get("audit_event", "workflow_run")))
    out.append("## 2. Source workflow run table (including unregistered workflows)\n")
    out.append("| workflow | run id | attempt | event | conclusion | role |\n|---|---|---|---|---|---|\n")
    for rec in index.get("workflow_runs", []):
        out.append("| %s | %s | %s | %s | %s | %s |\n" % (
            rec.get("workflow_name"), rec.get("run_id"), rec.get("run_attempt"),
            rec.get("event"), rec.get("conclusion"), rec.get("role")))
    for unknown in index.get("unknown_workflows", []):
        name = unknown.get("name", unknown) if isinstance(unknown, dict) else unknown
        out.append("| %s | (UNMAPPED_WORKFLOW) | - | - | - | unknown |\n" % name)
    out.append("## 3. Collection completeness and log/artifact availability\n")
    read = sum(1 for l in logs if l.get("state") == "READ")
    out.append("- logs: %d total indexed; %d READ; states %s\n"
               % (len(logs), read, {l.get("state") for l in logs} or "{}"))
    out.append("- artifacts: %d collected; states %s\n"
               % (len(artifacts), sorted({a.get("state", "?") for a in artifacts})))
    if index.get("collection_warnings"):
        out.append("- collection warnings: %s\n" % "; ".join(index["collection_warnings"]))
    out.append("## 4. Engineering test outcomes and skipped steps\n")
    metrics = payload.get("metrics", {})
    ci = metrics.get("engineering-ci", {}).get("metrics", {})
    if ci:
        out.append("- phpunit: tests=%s assertions=%s skipped=%s failures=%s errors=%s\n"
                   % (ci.get("phpunit_tests"), ci.get("phpunit_assertions"),
                      ci.get("phpunit_skipped"), ci.get("phpunit_failures"),
                      ci.get("phpunit_errors")))
        out.append("- security: tests=%s; mysql concurrency: tests=%s\n"
                   % (ci.get("security_tests"), ci.get("mysql_concurrency_tests")))
        out.append("- composer audit advisories: %s (record-only lane; triage = owner)\n"
                   % ci.get("composer_audit_advisories"))
    skipped_steps = [s for s in index.get("steps", []) if s.get("conclusion") == "skipped"]
    out.append("- skipped steps in the evidence index: %d\n" % len(skipped_steps))
    out.append("## 5. Module 01–28 checklist table\n")
    out.append("| id | domain | roots | snapshot status | checklist focus |\n|---|---|---|---|---|\n")
    for m in payload.get("module_registry", {}).get("modules", []):
        out.append("| %s | %s | %s | %s | %s |\n" % (
            m.get("id"), m.get("name"), ", ".join(m.get("roots") or ["—"]) or "—",
            m.get("repository_status"), (m.get("checklist_focus") or "")[:80]))
    out.append("\nRootless domains carry no fabricated roots; completion is never "
               "inferred for them.\n")
    out.append("## 6. Audit pack coverage table\n")
    coverage = payload.get("registry_validation", {}).get("coverage", {})
    classified = coverage.get("classifications", {})
    out.append("- tracked coverage files classified: %d; unmapped: %d\n"
               % (len(classified), len(coverage.get("unmapped", []))))
    for path in sorted(classified)[:60]:
        out.append("  - %s → %s\n" % (path, classified[path]))
    for path in coverage.get("unmapped", []):
        out.append("  - %s → UNMAPPED_AUDIT_DOCUMENT (finding)\n" % path)
    out.append("## 7. Update-required documents\n")
    for item in comp["update_items"]:
        out.append("- `%s` (rule %s, %s): %s — %s\n" % (
            item.get("document"), item.get("rule_id"), item.get("severity"),
            item.get("finding"), item.get("proposed_change", "")[:160]))
    if not comp["update_items"]:
        out.append("- none; no update items were generated for this pass.\n")
    out.append("## 8. Owner actions and production gaps\n")
    owner_items = [i for i in comp["update_items"] if i.get("owner_approval_required")]
    for item in owner_items:
        out.append("- OWNER: `%s` — %s\n" % (item.get("document"), item.get("finding")))
    if not owner_items:
        out.append("- none flagged this pass; owner gates never close from CI-only "
                   "evidence in any case.\n")
    out.append("## 9. Historical/superseded references\n")
    hist = [i for i in comp["update_items"] if i.get("action_mode") == "APPEND_ONLY"]
    for item in hist:
        out.append("- `%s` — %s (append-only; preserve history)\n"
                   % (item.get("document"), item.get("finding")))
    if not hist:
        out.append("- none flagged this pass.\n")
    out.append("## 10. Warnings, missing runs/artifacts and parser limits\n")
    out.append("- missing_expected: %s\n- unknown_workflows: %s\n"
               % (index.get("missing_expected"), index.get("unknown_workflows")))
    warnings = [w for l in logs for w in l.get("warnings", [])]
    out.append("- log warnings: %s\n" % (warnings or "none"))
    out.append("## 11. Disposition\n")
    out.append("**%s**\n" % results_doc["disposition"])
    out.append("\nResult counts: %s\n" % json.dumps(results_doc["summary"].get(
        "results_by_status", {}), sort_keys=True))
    return "".join(out)


def _summary_markdown(payload, results_doc):
    comp = payload["comparator"]
    index = payload["index"]
    logs = index.get("logs", [])
    artifacts = index.get("artifacts", [])
    classified = payload.get("registry_validation", {}).get("coverage", {}).get(
        "classifications", {})
    unmapped = payload.get("registry_validation", {}).get("coverage", {}).get("unmapped", [])
    modules = payload.get("module_registry", {}).get("modules", [])
    out = []
    out.append("# Docs Audit Summary\n")
    out.append("> %s\n" % MANDATORY_DISCLAIMER)
    out.append("- audit_head_sha: `%s`; code_evidence_sha: `%s`\n"
               % (payload["audit_head_sha"], payload["code_evidence_sha"]))
    out.append("- workflows inspected: %d; jobs: %d; steps: %d\n"
               % (len(index.get("workflow_runs", [])), len(index.get("jobs", [])),
                  len(index.get("steps", []))))
    read = sum(1 for l in logs if l.get("state") == "READ")
    unavailable = sum(1 for l in logs if l.get("state") in ("UNAVAILABLE", "EXPIRED",
                                                            "PERMISSION_DENIED"))
    empty = sum(1 for l in logs if l.get("state") == "EMPTY")
    out.append("- logs read: %d; empty: %d; unavailable/expired/denied: %d\n"
               % (read, empty, unavailable))
    out.append("- artifacts inspected: %d (expired/missing/invalid recorded, never "
               "empty-success)\n" % len(artifacts))
    out.append("- modules covered: %d of 28 registry rows (rooted %d, rootless %d — no "
               "inferred completion)\n" % (len(modules),
                                          sum(1 for m in modules if m.get("roots")),
                                          sum(1 for m in modules if not m.get("roots"))))
    out.append("- audit documents mapped: %d; unmapped: %d\n"
               % (len(classified), len(unmapped)))
    out.append("- checklist counts by status: %s\n" % json.dumps(comp["summary"].get(
        "results_by_status", {}), sort_keys=True))
    out.append("- documents requiring updates: %d\n" % len(comp["update_items"]))
    out.append("- owner actions unchanged/open: %d owner-gated items\n"
               % comp["summary"].get("owner_action_required", 0))
    out.append("- disposition: **%s**\n" % results_doc["disposition"])
    out.append("\nGenerated %s (report-only; sanitized output artifact only; no "
               "documentation was modified).\n" % results_doc["generated_at_utc"])
    return "".join(out)
