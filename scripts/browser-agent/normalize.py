#!/usr/bin/env python3
"""WO Phase 5 (§8): normalize the Agent Browser smoke's steps log.

steps.tsv (one line per step: scenario, step, status, detail, workaround)
becomes summary.json — the published evidence; screenshots and seed.json
are never published. Statuses: PASS, FAIL, KNOWN-FAIL (a step reproducing a
recorded finding, detail starting with its F-id).
"""

import argparse
import json
import re
import sys

STATUSES = ("PASS", "FAIL", "KNOWN-FAIL")


def normalize(text: str) -> dict:
    scenarios: dict[str, dict] = {}
    totals = {"passed": 0, "failed": 0, "known_fail": 0, "workaround": 0}
    for line in text.splitlines():
        if not line.strip():
            continue
        scenario, step, status, detail, workaround = (line.split("\t") + [""] * 5)[:5]
        if status not in STATUSES:
            raise ValueError(f"unknown step status {status!r}: {line!r}")
        if status == "KNOWN-FAIL" and not re.match(r"F-\d+", detail):
            raise ValueError(f"a KNOWN-FAIL step must name its finding: {line!r}")
        entry = scenarios.setdefault(scenario, {"name": scenario, "steps": []})
        is_workaround = workaround == "workaround"
        entry["steps"].append(
            {"name": step, "status": status, "detail": detail, "workaround": is_workaround}
        )
        totals["passed" if status == "PASS" else "failed" if status == "FAIL" else "known_fail"] += 1
        totals["workaround"] += is_workaround
    for entry in scenarios.values():
        entry["passed"] = sum(s["status"] == "PASS" for s in entry["steps"])
        entry["failed"] = sum(s["status"] == "FAIL" for s in entry["steps"])
        entry["known_fail"] = sum(s["status"] == "KNOWN-FAIL" for s in entry["steps"])
    return {"scenarios": list(scenarios.values()), "totals": totals}


def self_test() -> None:
    text = (
        "guest\thome\tPASS\ttext present\tno\n"
        "buyer\tsandbox\tKNOWN-FAIL\tF-11: button\tyes\n"
        "buyer\tdownload\tPASS\tsha256\tworkaround\n"
        "buyer\tcart\tFAIL\tcontrol absent\t\n"
    )
    summary = normalize(text)
    assert summary["totals"] == {"passed": 2, "failed": 1, "known_fail": 1, "workaround": 1}, summary["totals"]
    assert [s["name"] for s in summary["scenarios"]] == ["guest", "buyer"]
    assert summary["scenarios"][1]["steps"][0]["workaround"] is False
    assert summary["scenarios"][1]["steps"][1]["workaround"] is True
    for bad in ("a\tb\tMAYBE\tx\t", "a\tb\tKNOWN-FAIL\tnot a finding\t"):
        try:
            normalize(bad)
        except ValueError:
            continue
        raise AssertionError(f"accepted {bad!r}")
    print("normalize.py self-test OK")


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("steps", nargs="?", help="steps.tsv (stdin when omitted)")
    parser.add_argument("--environment", default="local")
    parser.add_argument("--run-id", default="")
    parser.add_argument("--base-url", default="")
    parser.add_argument("--tool-version", default="unknown")
    parser.add_argument("--self-test", action="store_true")
    args = parser.parse_args()

    if args.self_test:
        self_test()
        return 0

    text = open(args.steps, encoding="utf-8").read() if args.steps else sys.stdin.read()
    summary = normalize(text)
    summary.update(
        environment=args.environment,
        run_id=args.run_id,
        base_url=args.base_url,
        tool={"name": "agent-browser", "version": args.tool_version},
        # §8.4: the visual review is a separate, selective step, reported apart.
        vlm_visual_review="NOT_RUN",
    )
    json.dump(summary, sys.stdout, indent=2)
    print()
    return 0


if __name__ == "__main__":
    sys.exit(main())
