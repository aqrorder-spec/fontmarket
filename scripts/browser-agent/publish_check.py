#!/usr/bin/env python3
"""WO Phase 5: publish the smoke's outcome as a check run on the pushed SHA.

Job logs and artifacts need repository access; a check run's output does
not. Reads the evidence directory the workflow wrote (smoke.log, seed.log)
and posts one completed check run. The token is read from GH_TOKEN (the
job-scoped `github.token`, present only in the publisher's environment —
never echoed, never written). Environment: API, REPO, SHA, SMOKE_OUTCOME.
"""

import json
import os
import sys
import urllib.request

CHECK_NAME = "Browser Agent Smoke — five journeys"


def read(path: str) -> str:
    try:
        with open(path, encoding="utf-8", errors="replace") as handle:
            return handle.read()
    except OSError:
        return "(absent)\n"


def build_body(outdir: str) -> dict:
    outcome = os.environ.get("SMOKE_OUTCOME") or "neutral"
    smoke, seed = read(os.path.join(outdir, "smoke.log")), read(os.path.join(outdir, "seed.log"))
    lines = smoke.splitlines()
    totals = next((line for line in reversed(lines) if line.startswith("steps:")), "steps: (the smoke did not reach its summary)")
    flagged = [line.strip() for line in lines if line.lstrip().startswith(("[FAIL", "[KNOWN-FAIL"))]
    return {
        "name": CHECK_NAME,
        "head_sha": os.environ.get("SHA", ""),
        "status": "completed",
        "conclusion": {"success": "success", "failure": "failure"}.get(outcome, "neutral"),
        "output": {
            "title": totals,
            "summary": "**{}** (smoke step: {})\n\n```\n{}\n```".format(totals, outcome, "\n".join(flagged)),
            "text": "=== smoke.log ===\n{}\n=== seed.log (tail) ===\n{}".format(smoke[-30000:], seed[-3000:]),
        },
    }


def self_test() -> None:
    body = build_body("tests/browser-agent/fixtures/publish-check")
    assert body["output"]["title"] == "steps: 1 passed, 1 failed, 0 known-fail (recorded findings), 0 via workaround", body["output"]["title"]
    assert body["output"]["summary"].count("\n") == 5, body["output"]["summary"]
    assert "FAIL      ] the second step" in body["output"]["text"], "the full log travels in output.text"
    assert body["output"]["text"].endswith("OK (1 test, 30 assertions)\n"), body["output"]["text"][-80:]
    print("publish_check.py self-test OK")


def main() -> int:
    if sys.argv[1:] == ["--self-test"]:
        self_test()
        return 0
    body = build_body(sys.argv[1] if len(sys.argv) > 1 else "build/browser-agent")
    request = urllib.request.Request(
        "{}/repos/{}/check-runs".format(os.environ["API"], os.environ["REPO"]),
        data=json.dumps(body).encode(),
        method="POST",
        headers={
            "Authorization": "Bearer " + os.environ["GH_TOKEN"],
            "Accept": "application/vnd.github+json",
            "Content-Type": "application/json",
            "User-Agent": "browser-agent-smoke",
        },
    )
    with urllib.request.urlopen(request, timeout=30) as response:
        print("check run", json.load(response)["id"], "published:", body["output"]["title"])
    return 0


if __name__ == "__main__":
    sys.exit(main())
