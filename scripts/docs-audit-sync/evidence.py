"""Evidence normalization and provenance (work order §4.3/§12.1): every run, job,
step, log and artifact record points back to an exact run ID, attempt, SHA and
source. Skipped/cancelled/timed_out/neutral states are preserved verbatim —
never normalized into generic failure.
"""
import hashlib

import registry as reg


def sha256_hex(data):
    return hashlib.sha256(data).hexdigest()


def normalize_step(step):
    return {
        "number": step.get("number"),
        "name": step.get("name"),
        "status": step.get("status"),
        "conclusion": step.get("conclusion"),
        "started_at": step.get("started_at"),
        "completed_at": step.get("completed_at"),
    }


def normalize_job(job):
    return {
        "job_id": job.get("id"),
        "name": job.get("name"),
        "status": job.get("status"),
        "conclusion": job.get("conclusion"),
        "started_at": job.get("started_at"),
        "completed_at": job.get("completed_at"),
        "runner_name": job.get("runner_name"),
        "steps": [normalize_step(s) for s in (job.get("steps") or [])],
    }


def normalize_run(run, wf_registry):
    cls = reg.classify_run(run, wf_registry)
    return {
        "run_id": run.get("id"),
        "run_number": run.get("run_number"),
        "run_attempt": run.get("run_attempt", 1),
        "workflow_name": run.get("name"),
        "workflow_id": cls["workflow_id"],
        "workflow_file": run.get("path"),
        "mapped": cls["mapped"],
        "role": cls["role"],
        "event": run.get("event"),
        "status": run.get("status"),
        "conclusion": run.get("conclusion"),
        "head_sha": run.get("head_sha"),
        "head_branch": run.get("head_branch"),
        "html_url": run.get("html_url"),
        "created_at": run.get("created_at"),
        "updated_at": run.get("updated_at"),
        "jobs_url": run.get("jobs_url"),
    }


def build_evidence_record(run, jobs, wf_registry, artifacts=None, log_records=None):
    """A run with its jobs/steps fully normalized and classified; artifacts and
    log summaries attach with provenance."""
    rec = normalize_run(run, wf_registry)
    rec["jobs"] = [normalize_job(j) for j in (jobs or [])]
    rec["artifacts"] = list(artifacts or [])
    rec["logs"] = list(log_records or [])
    return rec


def build_log_record(run_id, run_attempt, job_id, job_name, state, data):
    """Sanitized log record: digest over the RAW bytes, size, retrieval state and
    redaction findings — the raw text itself is never retained."""
    import logs as logs_mod
    raw = data or b""
    summary = logs_mod.summarize_log(raw.decode("utf-8", "replace")) if raw else \
        {"sha256": sha256_hex(b""), "bytes": 0, "redaction_count": 0,
         "warnings": [], "findings": []}
    return {
        "run_id": run_id,
        "run_attempt": run_attempt,
        "job_id": job_id,
        "job_name": job_name,
        "state": state,
        "log_sha256": summary["sha256"],
        "bytes": summary["bytes"],
        "redaction_count": summary["redaction_count"],
        "warnings": summary["warnings"],
        "findings": summary["findings"],
    }


def build_artifact_record(run_id, artifact, state, data=None):
    return {
        "run_id": run_id,
        "artifact_id": artifact.get("id"),
        "name": artifact.get("name"),
        "size_in_bytes": artifact.get("size_in_bytes"),
        "expired": bool(artifact.get("expired")),
        "created_at": artifact.get("created_at"),
        "state": state,
        "sha256": sha256_hex(data) if data is not None else None,
    }


def missing_expected_steps(steps, expected_names):
    present = {s.get("name") for s in steps}
    return [name for name in expected_names if name not in present]


def filter_runs(runs, code_evidence_sha, default_branch="main"):
    """Only runs whose head_sha is the exact code-evidence SHA and whose branch is
    the default branch enter the evidence set; everything else is excluded with
    an explicit reason (forks, other SHAs, feature branches — AT-018)."""
    kept, excluded = [], []
    for run in runs:
        if run.get("head_sha") != code_evidence_sha:
            excluded.append({"run": run, "reason": "head_sha_mismatch"})
        elif run.get("head_branch") != default_branch:
            excluded.append({"run": run, "reason": "head_branch_not_default"})
        else:
            kept.append(run)
    return kept, excluded
