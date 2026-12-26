#!/usr/bin/env python3
"""HARN-09 evidence-pack manifest manager (RF-03 hardening, 2026-12-26 work order).

Owns every status mutation of build/harn09-evidence/manifest.json so that a
machine-readable result exists for EVERY matrix case and every blocked/skipped/
not-run state, and so that a missing evidence file is listed as absent rather
than silently omitted. Status rules (enforced here, unit-tested by
scripts/harness/tests/harn09-proof-hardening-tests.sh):

  registry denied      -> every runtime test BLOCKED, reason REGISTRY_ACCESS_DENIED;
                          disposition STATIC_ONLY_RUNTIME_BLOCKED (never a PASS).
  not reached          -> NOT_RUN with the abort reason.
  executed and failed   -> FAIL; runtime FAILED; disposition RUNTIME_FAILED.
  executed and passed   -> PASS (only ever written by the executing matrix).
  VERIFIED             -> NEVER emitted by this lane: it additionally requires the
                          owner-side local harness drill evidence (runbook §5),
                          so the best CI-executable outcome is RUNTIME_MATRIX_EXECUTED
                          with release_gate OPEN.

The workflow's CI-job status and the HARN-09 release gate are separate fields:
a green job is the evidence lane, never a runtime pass.
"""
import argparse
import hashlib
import json
import os
import sys

REPO = "aqrorder-spec/fontmarket"
IMAGES = [
    "quay.io/minio/minio:RELEASE.2025-10-15T17-29-55Z",
    "quay.io/minio/mc:RELEASE.2025-08-13T08-35-41Z",
]
TESTS = ["H09-T01", "H09-T02", "H09-T03", "H09-T04", "H09-T05",
         "H09-T06", "H09-T07", "H09-T08", "H09-T10"]
EVIDENCE_FILES = [
    "manifest.json", "compose-rendered.json", "registry-probe.log",
    "runtime-status.json", "live-proof.log", "image-inspect.log",
    "healthcheck-log.json", "dependency-observations.jsonl", "initializer.log",
    "bucket-verification.log", "restart-verification.log",
    "negative-control.log", "cleanup.log",
]
STATIC_DETAILS_PASS = [
    "exact [CMD, mc, ready, local] healthcheck array",
    "createbuckets service_healthy dependency gating",
    "exact pinned MinIO server + client images",
    "frozen ClamAV/Mailpit healthcheck surfaces",
    "loopback-only port bindings",
    "no weakened-gate patterns (|| true / exit 0)",
]
RELEASE_GATE_NOTE = (
    "OPEN - a green CI job is the evidence lane, never a runtime pass; "
    "VERIFIED additionally requires the owner-side local harness drill "
    "evidence (runbook §5)"
)
CI_JOB_NOTE = (
    "the CI job status and the HARN-09 release gate are separate fields: "
    "a green job records evidence, it is never a runtime pass"
)

TEST_STATUSES = ("PASS", "FAIL", "NOT_RUN", "SKIPPED", "BLOCKED")
REGISTRY_STATUSES = ("granted-anonymous", "granted-credentials", "denied", "unknown")
STATIC_STATUSES = ("PASS", "FAIL", "NOT_RUN")
RUNTIME_STATUSES = ("EXECUTED", "FAILED", "BLOCKED", "NOT_RUN")
CLEANUP_STATUSES = ("OK", "FAILED", "NOT_RUN")


def utc_now():
    import datetime
    return datetime.datetime.now(datetime.timezone.utc).strftime(
        "%Y-%m-%dT%H:%M:%SZ")


def manifest_path(d):
    return os.path.join(d, "manifest.json")


def load(d):
    p = manifest_path(d)
    if not os.path.isfile(p):
        sys.stderr.write("harn09-manifest: %s not found — run the init "
                         "subcommand first\n" % p)
        sys.exit(2)
    with open(p, "r", encoding="utf-8") as f:
        return json.load(f)


def save(d, data):
    os.makedirs(d, exist_ok=True)
    data["manifest_updated_at"] = utc_now()
    body = json.dumps(data, indent=2, sort_keys=False) + "\n"
    json.loads(body)  # self-check: never write invalid JSON
    tmp = manifest_path(d) + ".tmp"
    with open(tmp, "w", encoding="utf-8") as f:
        f.write(body)
    os.replace(tmp, manifest_path(d))


def fresh_manifest(commit, run_id):
    return {
        "schema_version": 1,
        "repository": REPO,
        "commit": commit,
        "workflow_run_id": run_id,
        "created_at": utc_now(),
        "static_contract": {"status": "NOT_RUN", "details": []},
        "registry": {"status": "unknown", "images": list(IMAGES)},
        "runtime": {
            "status": "NOT_RUN",
            "reason_code": None,
            "tests": {t: "NOT_RUN" for t in TESTS},
            "test_reasons": {},
        },
        "disposition": "PENDING",
        "cleanup": {"status": "NOT_RUN", "details": []},
        "files": {f: "absent" for f in EVIDENCE_FILES},
        "checksums": {},
        "ci_job": {"conclusion": "EVIDENCE_LANE", "note": CI_JOB_NOTE},
        "release_gate": {"status": "OPEN", "note": RELEASE_GATE_NOTE},
    }


def write_runtime_status(d, data):
    rs = {
        "status": data["runtime"]["status"],
        "reason_code": data["runtime"]["reason_code"],
        "tests": data["runtime"]["tests"],
        "test_reasons": data["runtime"]["test_reasons"],
        "disposition": data["disposition"],
        "release_gate": data["release_gate"],
        "updated_at": utc_now(),
    }
    body = json.dumps(rs, indent=2) + "\n"
    json.loads(body)
    with open(os.path.join(d, "runtime-status.json"), "w", encoding="utf-8") as f:
        f.write(body)


def finalize(d, data):
    rt = data["runtime"]
    tests = rt["tests"]
    # RF-02/RF-03 honesty rules: only an executed-and-satisfied assertion is PASS;
    # a FAIL anywhere maps runtime FAILED; unreached tests carry the abort reason.
    abort_at = rt.get("aborted_at")
    for t, st in tests.items():
        if st == "NOT_RUN" and t not in rt["test_reasons"]:
            if abort_at:
                rt["test_reasons"][t] = "not reached - matrix aborted at %s" % abort_at
            elif rt["status"] == "BLOCKED" and rt["reason_code"]:
                rt["test_reasons"][t] = rt["reason_code"]
    if "FAIL" in tests.values():
        rt["status"] = "FAILED"
        data["disposition"] = "RUNTIME_FAILED"
    elif data["registry"]["status"] == "denied":
        data["disposition"] = "STATIC_ONLY_RUNTIME_BLOCKED"
    elif rt["status"] == "BLOCKED":
        data["disposition"] = "STATIC_ONLY_RUNTIME_BLOCKED"
    elif all(tests.get(t) == "PASS" for t in TESTS):
        # VERIFIED is deliberately NOT emitted by this lane: it additionally
        # requires the owner-side local drill evidence (runbook §5).
        data["disposition"] = "RUNTIME_MATRIX_EXECUTED"
    else:
        data["disposition"] = "PARTIAL"
    # Missing evidence files are listed as absent, never silently omitted.
    data["files"] = {
        f: ("present" if os.path.isfile(os.path.join(d, f)) else "absent")
        for f in EVIDENCE_FILES
    }
    data["checksums"] = {}
    for f, state in data["files"].items():
        if state == "present":
            h = hashlib.sha256()
            with open(os.path.join(d, f), "rb") as fh:
                for chunk in iter(lambda: fh.read(65536), b""):
                    h.update(chunk)
            data["checksums"][f] = h.hexdigest()
    save(d, data)
    write_runtime_status(d, data)


def render_summary(d, data):
    st = data["static_contract"]["status"]
    if st == "PASS":
        static_line = ("Static compose contract: PASS - the compose-contract "
                       "assertions executed and passed this run ("
                       + "; ".join(STATIC_DETAILS_PASS) + ")")
    elif st == "FAIL":
        static_line = ("Static compose contract: FAIL - a frozen-surface "
                       "assertion failed; see the workflow step log")
    else:
        static_line = ("Static compose contract: NOT RUN - the assertion "
                       "step did not complete (see the workflow step log)")

    reg = data["registry"]["status"]
    reg_line = {
        "denied": "Registry access: DENIED - anonymous quay.io pull denied for "
                   "both pinned images (HARN-10; no QUAY_USERNAME/QUAY_TOKEN "
                   "repository secrets)",
        "granted-anonymous": "Registry access: GRANTED (anonymous pull)",
        "granted-credentials": "Registry access: GRANTED (QUAY_USERNAME/QUAY_TOKEN repository secrets)",
    }.get(reg, "Registry access: UNKNOWN - probe outcome undetermined")

    rt = data["runtime"]
    tests = rt["tests"]
    n_pass = sum(1 for v in tests.values() if v == "PASS")
    n_fail = sum(1 for v in tests.values() if v == "FAIL")
    n_other = len(TESTS) - n_pass - n_fail
    if rt["status"] == "EXECUTED":
        runtime_line = ("Runtime proof matrix: EXECUTED - per-case verdicts "
                        "recorded in manifest.json (%d PASS / %d FAIL / %d other) "
                        "- a failed case is a FAIL, never a silent skip"
                        % (n_pass, n_fail, n_other))
    elif rt["status"] == "FAILED":
        runtime_line = ("Runtime proof matrix: FAILED - per-case verdicts in "
                        "manifest.json (%d PASS / %d FAIL / %d other)"
                        % (n_pass, n_fail, n_other))
    elif rt["status"] == "BLOCKED" and rt["reason_code"] == "REGISTRY_ACCESS_DENIED":
        runtime_line = ("Runtime proof matrix: BLOCKED - REGISTRY ACCESS - "
                        "registry denied - CI evidence lane completed; HARN-09 "
                        "runtime remains BLOCKED. This is NOT a CI-job failure, "
                        "but the HARN-09 release gate remains OPEN.")
    elif rt["status"] == "BLOCKED":
        runtime_line = ("Runtime proof matrix: BLOCKED - %s - the matrix was "
                        "not executed this run; never a pass" % rt["reason_code"])
    else:
        runtime_line = ("Runtime proof matrix: NOT RUN (unexpected state '%s') "
                        "- investigate the matrix/recorder steps" % rt["status"])

    cleanup_line = "Cleanup: %s" % data["cleanup"]["status"]
    disp = data["disposition"]
    if disp == "STATIC_ONLY_RUNTIME_BLOCKED":
        disp_line = ("Disposition: HARN-09: STATIC CONTRACT VERIFIED; RUNTIME "
                     "PROOF BLOCKED - REGISTRY ACCESS - runtime proof incomplete; "
                     "the release gate stays OPEN; the closure route is the "
                     "owner-side evidence pack (runbook §5) or repository secrets")
    elif disp == "RUNTIME_MATRIX_EXECUTED":
        disp_line = ("Disposition: RUNTIME_MATRIX_EXECUTED - every live case "
                     "executed and passed this run; the release gate STAYS OPEN: "
                     "VERIFIED additionally requires the owner-side local "
                     "harness drill evidence (runbook §5)")
    elif disp == "RUNTIME_FAILED":
        disp_line = ("Disposition: RUNTIME_FAILED - see manifest.json for the "
                     "failing case; the release gate stays OPEN")
    elif disp == "PARTIAL":
        disp_line = ("Disposition: PARTIAL - some cases NOT_RUN; see "
                     "manifest.json; the release gate stays OPEN")
    else:
        disp_line = "Disposition: PENDING - the run did not complete"

    missing = [f for f, s in data["files"].items() if s == "absent"]
    files_line = ("Evidence artifact: build/harn09-evidence/ (manifest.json "
                  "carries the per-case H09-T01..T08+T10 statuses"
                  + ("; explicitly absent this run: " + ", ".join(missing)
                     if missing and rt["status"] not in ("NOT_RUN",) else "")
                  + ")")
    return "\n".join([
        "## HARN-09 outcome (static vs runtime - reported separately; manifest-reported)",
        "",
        "- " + static_line,
        "- " + reg_line,
        "- " + runtime_line,
        "- " + cleanup_line,
        "- " + disp_line,
        ("- Release gate: %s - %s"
         % (data["release_gate"]["status"], CI_JOB_NOTE)),
        "- " + files_line,
        "",
    ])


def main():
    ap = argparse.ArgumentParser(prog="harn09-manifest.py",
                                 description="HARN-09 evidence manifest manager")
    ap.add_argument("--dir", default="build/harn09-evidence",
                    help="evidence directory (default: build/harn09-evidence)")
    sub = ap.add_subparsers(dest="cmd", required=True)

    p = sub.add_parser("init")
    p.add_argument("--commit", required=True)
    p.add_argument("--run-id", default="local")

    p = sub.add_parser("set-static")
    p.add_argument("status", choices=STATIC_STATUSES)

    p = sub.add_parser("set-registry")
    p.add_argument("status", choices=REGISTRY_STATUSES)

    p = sub.add_parser("skip-matrix")
    p.add_argument("--reason", required=True)
    p.add_argument("--note", default="")

    p = sub.add_parser("set-test")
    p.add_argument("test_id", choices=TESTS)
    p.add_argument("status", choices=TEST_STATUSES)
    p.add_argument("--reason", default=None)

    p = sub.add_parser("set-runtime")
    p.add_argument("status", choices=RUNTIME_STATUSES)
    p.add_argument("--reason-code", default=None)

    p = sub.add_parser("set-cleanup")
    p.add_argument("status", choices=CLEANUP_STATUSES)
    p.add_argument("--detail", default="")

    p = sub.add_parser("abort")
    p.add_argument("test_id", choices=TESTS)

    sub.add_parser("finalize")
    sub.add_parser("summary")

    a = ap.parse_args()
    d = a.dir

    if a.cmd == "init":
        data = fresh_manifest(a.commit, a.run_id)
        save(d, data)
        print("[harn09-manifest] initialized %s (commit %s, run %s)"
              % (manifest_path(d), a.commit, a.run_id))
        return

    data = load(d)

    if a.cmd == "set-static":
        data["static_contract"]["status"] = a.status
        data["static_contract"]["details"] = (STATIC_DETAILS_PASS
                                              if a.status == "PASS" else
                                              ["see the workflow static-assertion step log"])
        save(d, data)
        print("[harn09-manifest] static contract -> %s" % a.status)

    elif a.cmd == "set-registry":
        data["registry"]["status"] = a.status
        save(d, data)
        print("[harn09-manifest] registry -> %s" % a.status)

    elif a.cmd == "skip-matrix":
        if data["runtime"]["status"] != "NOT_RUN":
            print("[harn09-manifest] skip-matrix no-op: runtime status is "
                  "'%s' (an executed/recorded state is never overwritten)"
                  % data["runtime"]["status"])
            return
        data["runtime"]["status"] = "BLOCKED"
        data["runtime"]["reason_code"] = a.reason
        for t in TESTS:
            if data["runtime"]["tests"][t] == "NOT_RUN":
                data["runtime"]["tests"][t] = "BLOCKED"
                data["runtime"]["test_reasons"][t] = a.reason
        save(d, data)
        lp = os.path.join(d, "live-proof.log")
        if not os.path.exists(lp):
            with open(lp, "w", encoding="utf-8") as f:
                f.write("[harn09] runtime proof matrix NOT executed: %s%s\n"
                        "[harn09] a skipped/blocked matrix is never a pass "
                        "(recorded %s)\n"
                        % (a.reason,
                           " - " + a.note if a.note else "",
                           utc_now()))
        finalize(d, data)
        print("[harn09-manifest] runtime matrix -> BLOCKED (%s); "
              "runtime-status.json + live-proof.log recorded" % a.reason)

    elif a.cmd == "set-test":
        data["runtime"]["tests"][a.test_id] = a.status
        if a.reason:
            data["runtime"]["test_reasons"][a.test_id] = a.reason
        else:
            data["runtime"]["test_reasons"].pop(a.test_id, None)
        save(d, data)
        print("[harn09-manifest] %s -> %s" % (a.test_id, a.status))

    elif a.cmd == "set-runtime":
        data["runtime"]["status"] = a.status
        if a.reason_code:
            data["runtime"]["reason_code"] = a.reason_code
        save(d, data)
        print("[harn09-manifest] runtime -> %s" % a.status)

    elif a.cmd == "set-cleanup":
        data["cleanup"]["status"] = a.status
        if a.detail:
            data["cleanup"]["details"] = [a.detail]
        save(d, data)
        print("[harn09-manifest] cleanup -> %s" % a.status)

    elif a.cmd == "abort":
        data["runtime"]["aborted_at"] = a.test_id
        save(d, data)
        print("[harn09-manifest] matrix abort point -> %s" % a.test_id)

    elif a.cmd == "finalize":
        finalize(d, data)
        print("[harn09-manifest] finalized: disposition %s; files %s"
              % (data["disposition"],
                 sum(1 for s in data["files"].values() if s == "present")))

    elif a.cmd == "summary":
        finalize(d, data)
        sys.stdout.write(render_summary(d, data))
        return


if __name__ == "__main__":
    main()
