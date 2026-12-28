"""Docs Audit Synchronizer CLI (Phase 1, report-only — work order §5/§13).

Two subcommands:
  resolve-target       — trust checks + audit_head/code_evidence resolution
  collect-and-compare  — Actions evidence collection, comparison, report writing

Phase 1 never writes to the repository, never reruns any engineering suite,
never dispatches a source workflow, and never requests write permissions.
"""
import argparse
import json
import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

import artifacts as artifacts_mod  # noqa: E402
import compare  # noqa: E402
import evidence as ev  # noqa: E402
import git_diff  # noqa: E402
import github_api  # noqa: E402
import logs as logs_mod  # noqa: E402
import parsers.ci as p_ci  # noqa: E402
import parsers.generic as p_generic  # noqa: E402
import parsers.harness_harn09 as p_harn  # noqa: E402
import parsers.schema_contract as p_schema  # noqa: E402
import registry as reg  # noqa: E402
import report  # noqa: E402

DEFAULT_REPOSITORY = "aqrorder-spec/fontmarket"
DOCS_TO_LOAD = (
    "README.md", "docs/PROGRESS.md", "docs/MEMORY.md", "docs/SDD_LEDGER.md",
    "docs/audit/HARNESS/HARNESS-AUDIT.md",
    "docs/audit/implementation/MODULE-EVIDENCE.csv",
    "docs/audit/OWNER-VERIFICATION-CHECKLIST.md",
    "docs/audit/MODULE-28-MASTER-INVENTORY.md",
)
PARSER_BY_WORKFLOW_ID = {
    "engineering-ci": p_ci.parse,
    "schema-contract-matrix": p_schema.parse,
    "harness-harn09": p_harn.parse,
    "asset-s3-local-proof": p_generic.parse,
}


class TargetError(Exception):
    pass


def _load_event(event_path):
    with open(event_path, encoding="utf-8") as f:
        return json.load(f)


def _git_ok(cwd, *args):
    try:
        return git_diff.git(list(args), cwd=cwd)
    except git_diff.GitDiffError as exc:
        raise TargetError(str(exc))


def _is_ancestor(cwd, sha, branch):
    """True when sha is an ancestor of the branch tip — preferring the
    tracking ref origin/<branch> and falling back to the local branch (the
    ancestor check itself is read-only)."""
    import subprocess
    for ref in ("refs/remotes/origin/%s" % branch, "refs/heads/%s" % branch):
        probe = subprocess.run(["git", "rev-parse", "--verify", "--quiet", ref],
                               cwd=cwd, capture_output=True)
        if probe.returncode == 0:
            check = subprocess.run(["git", "merge-base", "--is-ancestor", sha, ref],
                                   cwd=cwd, capture_output=True)
            return check.returncode == 0
    return False


def resolve_target(event_path, dispatch_head_sha, repository, cwd=".", output_path=None):
    """Validate the event, separate audit_head_sha from code_evidence_sha and
    emit outputs. Trust checks: same repository, default branch, push source
    event; dispatch SHAs must be ancestors of the default-branch tip."""
    event = _load_event(event_path)
    event_repo = (event.get("repository") or {}).get("full_name")
    default_branch = (event.get("repository") or {}).get("default_branch", "main")
    if event_repo and event_repo != repository:
        raise TargetError("event repository %r does not match %r" % (event_repo, repository))

    if "workflow_run" in event:
        wr = event["workflow_run"]
        head_repo = (wr.get("head_repository") or {}).get("full_name")
        if head_repo != repository:
            raise TargetError("foreign repository workflow run rejected: %s" % head_repo)
        if wr.get("head_branch") != default_branch:
            raise TargetError("workflow_run head_branch %r is not the default branch"
                              % wr.get("head_branch"))
        if wr.get("event") != "push":
            raise TargetError("non-push source event %r is not eligible as the default "
                              "code-evidence baseline" % wr.get("event"))
        audit_head = wr.get("head_sha")
        audit_event = "workflow_run"
    else:
        audit_event = "workflow_dispatch"
        if dispatch_head_sha:
            obj_type = _git_ok(cwd, "cat-file", "-t", dispatch_head_sha)
            if obj_type.strip() != "commit":
                raise TargetError("dispatch head_sha %s is not a commit in this repository"
                                  % dispatch_head_sha)
            if not _is_ancestor(cwd, dispatch_head_sha, default_branch):
                raise TargetError("dispatch head_sha %s is not an ancestor of %s "
                                  "(non-main diagnostic mode is not enabled in Phase 1)"
                                  % (dispatch_head_sha, default_branch))
            audit_head = dispatch_head_sha
        else:
            audit_head = _git_ok(cwd, "rev-parse", "HEAD").strip()
    if not (isinstance(audit_head, str) and len(audit_head) == 40):
        raise TargetError("audit head SHA malformed: %r" % audit_head)

    code_evidence = git_diff.code_evidence_sha(audit_head, cwd=cwd)
    out = {
        "audit_head_sha": audit_head,
        "code_evidence_sha": code_evidence,
        "code_short_sha": code_evidence[:12],
        "audit_event": audit_event,
    }
    if output_path:
        with open(output_path, "a", encoding="utf-8") as f:
            for key in ("audit_head_sha", "code_evidence_sha", "code_short_sha"):
                f.write("%s=%s\n" % (key, out[key]))
    return out


def _load_doc_contents(repo_root, paths=DOCS_TO_LOAD):
    contents = {}
    for rel in paths:
        path = os.path.join(repo_root, rel)
        if os.path.isfile(path):
            with open(path, encoding="utf-8", errors="replace") as f:
                contents[rel] = f.read()
    return contents


def _bounded(data, cap, warning):
    if data is None or len(data) <= cap:
        return data, None
    return data[:cap], warning


def collect_and_compare(repository, audit_head_sha, code_evidence_sha, output,
                         read_all_job_logs, download_artifacts, report_only,
                         repo_root=".", token=None, now=None):
    if not report_only:
        raise ValueError("Phase 1 is report-only; refusing any write mode")
    import datetime
    now = now or datetime.datetime.now(datetime.timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ")

    registries = reg.load_registries(repo_root)
    wf_registry = registries["workflow"]
    module_registry = registries["module"]
    documentation_map = registries["documentation_map"]

    wf_findings = reg.validate_workflow_registry(wf_registry, repo_root=repo_root)
    module_findings = reg.validate_module_registry(module_registry, repo_root=repo_root)
    tracked_files = reg.list_tracked_all(repo_root)
    coverage = reg.coverage(tracked_files, documentation_map)
    # Document-target validation runs over ALL tracked files: the map also
    # targets README.md and the canonical ledgers outside the coverage roots.
    missing_documents = reg.validate_document_targets(documentation_map,
                                                       reg.list_all_tracked(repo_root))
    registry_validation = {
        "workflow_findings": wf_findings,
        "module_findings": module_findings,
        "coverage": coverage,
        "missing_documents": missing_documents,
    }

    code_paths = git_diff.commit_changed_paths(code_evidence_sha, cwd=repo_root)
    docs_delta = git_diff.diff_paths(code_evidence_sha, audit_head_sha, cwd=repo_root)
    applicable = reg.applicable_workflows(code_paths, wf_registry)

    api = github_api.GitHubAPI(repository, token=token or github_api.token_from_env())
    runs_result = api.list_runs(code_evidence_sha)
    collection_error = runs_result.get("error")
    kept, excluded = ev.filter_runs(runs_result.get("runs", []) or [],
                                     code_evidence_sha)

    run_records, unknown_workflows, waiting_for, missing_expected = [], [], [], []
    log_findings, artifact_inventory = [], []
    metrics_by_workflow = {}
    ci_tests_job = {"conclusion": None, "missing_steps": []}

    wf_by_id = {w["id"]: w for w in wf_registry["workflows"]}
    runs_by_workflow = {}
    for run in kept:
        cls = reg.classify_run(run, wf_registry)
        runs_by_workflow.setdefault(cls["workflow_id"], []).append(run)

    for wf_id in applicable:
        entry = wf_by_id.get(wf_id)
        if entry is None or entry.get("consumer"):
            continue
        push_runs = [r for r in runs_by_workflow.get(wf_id, []) if r.get("event") == "push"]
        if not push_runs:
            missing_expected.append(wf_id)
            continue
        non_terminal = [r for r in push_runs if r.get("status") != "completed"]
        if non_terminal:
            waiting_for.append(wf_id)
            continue

    for run in kept:
        cls = reg.classify_run(run, wf_registry)
        if not cls["mapped"]:
            unknown_workflows.append({"run_id": run.get("id"), "name": run.get("name"),
                                      "event": run.get("event"),
                                      "conclusion": run.get("conclusion")})
        if cls["role"] != "source":
            run_records.append(ev.build_evidence_record(run, [], wf_registry))
            continue
        if run.get("status") != "completed":
            run_records.append(ev.build_evidence_record(run, [], wf_registry))
            continue

        jobs_result = api.list_jobs(run.get("id"), run.get("run_attempt", 1))
        jobs = jobs_result.get("jobs", []) or []
        log_records = []
        redacted_log_text = []
        run_log_budget = github_api.DEFAULT_LIMITS["max_log_bytes_per_run"]
        for job in jobs:
            state, data = "NOT_APPLICABLE", None
            if read_all_job_logs:
                fetched = api.get_job_log(job.get("id"))
                state = fetched["state"]
                data = fetched["data"]
                if data is not None:
                    data, warn = _bounded(data, run_log_budget, "LOG_LIMIT_EXCEEDED")
                    if warn:
                        state = "LIMIT_EXCEEDED"
                    run_log_budget -= len(data or b"")
                    if run_log_budget <= 0:
                        read_all_job_logs = False  # stop further downloads this run
                redacted_log_text.append(logs_mod.redact(
                    (data or b"").decode("utf-8", "replace"))[0])
            log_records.append(ev.build_log_record(
                run.get("id"), run.get("run_attempt", 1), job.get("id"),
                job.get("name"), state, data))
            log_findings.append(log_records[-1])
        artifacts = []
        if download_artifacts:
            arts_result = api.list_artifacts(run.get("id"))
            for artifact in arts_result.get("artifacts", []) or []:
                if artifact.get("expired"):
                    rec = ev.build_artifact_record(run.get("id"), artifact, "EXPIRED")
                    artifacts.append(rec)
                    artifact_inventory.append(dict(rec, entries=[]))
                    continue
                dl = api.download_artifact(artifact.get("id"),
                                            declared_size=artifact.get("size_in_bytes"))
                if dl["state"] != "READ":
                    rec = ev.build_artifact_record(run.get("id"), artifact, dl["state"])
                    artifacts.append(rec)
                    artifact_inventory.append(dict(rec, entries=[]))
                    continue
                inspected = artifacts_mod.inspect_zip(dl["data"])
                rec = ev.build_artifact_record(run.get("id"), artifact, "READ", dl["data"])
                rec["zip_state"] = inspected["state"]
                rec["warnings"] = inspected["warnings"]
                rec["expanded_bytes"] = inspected["expanded_bytes"]
                rec["entries"] = inspected["entries"]
                artifacts.append(rec)
                artifact_inventory.append({k: rec[k] for k in
                                           ("run_id", "artifact_id", "name", "state",
                                            "sha256", "expired", "zip_state")})
        record = ev.build_evidence_record(run, jobs, wf_registry, artifacts=artifacts,
                                          log_records=log_records)
        run_records.append(record)

        parser = PARSER_BY_WORKFLOW_ID.get(cls["workflow_id"], p_generic.parse)
        parsed = parser("\n".join(redacted_log_text))
        metrics_by_workflow[cls["workflow_id"]] = parsed
        if cls["workflow_id"] == "engineering-ci":
            tests_job = next((j for j in jobs if (j.get("name") or "").startswith("PHP")
                              or j.get("name") == "tests"), None)
            if tests_job:
                steps = [ev.normalize_step(s) for s in (tests_job.get("steps") or [])]
                ci_tests_job = {
                    "conclusion": tests_job.get("conclusion"),
                    "missing_steps": ev.missing_expected_steps(steps, p_ci.REQUIRED_STEPS),
                }
            else:
                ci_tests_job = {"conclusion": "skipped", "missing_steps": list(p_ci.REQUIRED_STEPS)}

    collection_warnings = []
    if collection_error:
        collection_warnings.append("collection error: %s" % collection_error.get("category"))
    collection_warnings.extend(
        "excluded run %s: %s" % (e["run"].get("id"), e["reason"]) for e in excluded)

    doc_contents = _load_doc_contents(repo_root)
    ctx = {
        "audit_head_sha": audit_head_sha,
        "code_evidence_sha": code_evidence_sha,
        "code_paths": code_paths,
        "docs_delta": docs_delta,
        "doc_contents": doc_contents,
        "workflow_registry": wf_registry,
        "evidence": {
            "runs": run_records,
            "waiting_for": waiting_for,
            "missing_expected": missing_expected,
            "metrics": metrics_by_workflow,
            "ci_tests_job": ci_tests_job,
            "collection_error": collection_error,
        },
        "registry_validation": registry_validation,
        "module_registry": module_registry,
        "documentation_map": documentation_map,
        "tracked_files": tracked_files,
        "now": now,
    }
    comp = compare.run_comparator(ctx)

    index = {
        "workflow_runs": run_records,
        "jobs": [j for r in run_records for j in r["jobs"]],
        "steps": [s for r in run_records for j in r["jobs"] for s in j["steps"]],
        "logs": [l for r in run_records for l in r["logs"]] or log_findings,
        "artifacts": [a for r in run_records for a in r["artifacts"]],
        "missing_expected": missing_expected,
        "unknown_workflows": unknown_workflows,
        "collection_warnings": collection_warnings,
    }
    payload = {
        "repository": repository,
        "audit_head_sha": audit_head_sha,
        "code_evidence_sha": code_evidence_sha,
        "audit_event": "workflow_run",
        "index": index,
        "comparator": comp,
        "registry_validation": registry_validation,
        "changed_paths": {"code_paths": code_paths, "docs_delta": docs_delta},
        "log_findings": log_findings,
        "artifact_inventory": artifact_inventory,
        "metrics": metrics_by_workflow,
        "module_registry": module_registry,
        "documentation_map": documentation_map,
        "tracked_files": tracked_files,
    }
    files = report.write_reports(output, payload, now=now)
    return {"disposition": comp["disposition"], "files": files,
            "collection_error": collection_error,
            "waiting_for": waiting_for, "missing_expected": missing_expected}


def main(argv=None):
    ap = argparse.ArgumentParser(prog="sync.py", description="Docs Audit Synchronizer "
                                     "(Phase 1, report-only)")
    sub = ap.add_subparsers(dest="cmd", required=True)

    rt = sub.add_parser("resolve-target")
    rt.add_argument("--event", required=True)
    rt.add_argument("--dispatch-head-sha", default="")
    rt.add_argument("--repository", default=DEFAULT_REPOSITORY)
    rt.add_argument("--output", default="")
    rt.add_argument("--cwd", default=".")

    cc = sub.add_parser("collect-and-compare")
    cc.add_argument("--repository", default=DEFAULT_REPOSITORY)
    cc.add_argument("--audit-head-sha", required=True)
    cc.add_argument("--code-evidence-sha", required=True)
    cc.add_argument("--output", required=True)
    cc.add_argument("--read-all-job-logs", action="store_true")
    cc.add_argument("--download-artifacts", action="store_true")
    cc.add_argument("--report-only", action="store_true")
    cc.add_argument("--repo-root", default=".")
    cc.add_argument("--github-token", default="")

    args = ap.parse_args(argv)
    if args.cmd == "resolve-target":
        try:
            out = resolve_target(args.event, args.dispatch_head_sha, args.repository,
                                  cwd=args.cwd, output_path=(args.output or None))
        except TargetError as exc:
            print("resolve-target FAILED: %s" % exc, file=sys.stderr)
            return 2
        for key in ("audit_head_sha", "code_evidence_sha", "code_short_sha"):
            print("%s=%s" % (key, out[key]))
        return 0

    try:
        result = collect_and_compare(
            args.repository, args.audit_head_sha, args.code_evidence_sha,
            args.output, args.read_all_job_logs, args.download_artifacts,
            args.report_only, repo_root=args.repo_root,
            token=(args.github_token or None))
    except (TargetError, ValueError) as exc:
        print("collect-and-compare FAILED: %s" % exc, file=sys.stderr)
        return 2
    print("disposition=%s" % result["disposition"])
    print("files=%s" % ",".join(result["files"]))
    return 0


if __name__ == "__main__":
    sys.exit(main())
