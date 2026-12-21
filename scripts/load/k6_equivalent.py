#!/usr/bin/env python3
"""k6-equivalent load driver for the FontMarket catalog smoke profile
(RUNBOOK: LOAD_TESTING — executes scripts/load/k6-catalog.js's scenario
verbatim: ramping VUs 0 -> VUS over 30s, hold DURATION, 30s ramp-down;
per-iteration GET sequence /catalog/products, product detail, /search?q=serif,
/catalog/collections with think-time 1+rand / 1+rand / 1+rand / 2+2*rand).

k6 is not installable in this sandbox; this driver reproduces the
scenario's traffic shape and reports the same acceptance metrics the
runbook gates on: http_req_failed rate, p50/p95/p99 http_req_duration,
req/s. Gates (smoke): failed < 1% and p95 < 500 ms.

Usage: k6_equivalent.py <BASE_URL> <VUS> <DURATION_SECONDS>
"""
import http.client
import json
import random
import statistics
import sys
import threading
import time
from urllib.parse import urlparse

BASE_URL = sys.argv[1] if len(sys.argv) > 1 else "http://127.0.0.1:8080"
VUS = int(sys.argv[2] if len(sys.argv) > 2 else 20)
DURATION = int(sys.argv[3] if len(sys.argv) > 3 else 300)

host = urlparse(BASE_URL).hostname
port = urlparse(BASE_URL).port or 80

LOCK = threading.Lock()
LATENCIES = []          # (elapsed, status, seconds)
ITERATIONS = [0]

STOP_AT = time.monotonic() + 30 + DURATION + 30  # ramp-up + hold + ramp-down


def http_get(path):
    conn = http.client.HTTPConnection(host, port, timeout=10)

    started = time.monotonic()
    try:
        conn.request("GET", path, headers={"Accept": "text/html"})
        resp = conn.getresponse()
        resp.read()
        status = resp.status
    except Exception as exc:  # connection errors count as failures (k6 http_req_failed)
        status = -1 if "refused" in str(exc).lower() or "timeout" in str(exc).lower() else 0
    finally:
        conn.close()

    elapsed = time.monotonic() - started

    with LOCK:
        LATENCIES.append((time.monotonic(), status, elapsed))


def vu_loop(vu_index, start_after):
    """One virtual user: waits for its ramp slot, then iterates the k6
    default function with the exact think-time sequence."""
    time.sleep(max(0.0, start_after - time.monotonic()))

    random.seed(1000 + vu_index)

    while time.monotonic() < STOP_AT:
        http_get("/catalog/products")
        time.sleep(1 + random.random())

        http_get("/catalog/products/example-font")
        time.sleep(1 + random.random())

        http_get("/search?q=serif")
        time.sleep(1 + random.random())

        http_get("/catalog/collections")
        time.sleep(2 + random.random() * 2)

        with LOCK:
            ITERATIONS[0] += 1


def percentile(sorted_values, pct):
    if not sorted_values:
        return 0.0
    idx = min(len(sorted_values) - 1, int(round((pct / 100.0) * (len(sorted_values) - 1))))
    return sorted_values[idx]


def main():
    threads = []
    run_started = time.monotonic()

    # Ramping VUs: linear 0 -> VUS across the 30s ramp-up.
    for i in range(VUS):
        start_after = run_started + (i + 1) * (30.0 / VUS)
        t = threading.Thread(target=vu_loop, args=(i, start_after), daemon=True)
        t.start()
        threads.append(t)

    for t in threads:
        t.join()

    total = len(LATENCIES)
    failures = [l for _, s, _ in LATENCIES if s < 200 or s >= 400]
    ok_durations = sorted(d for _, s, d in LATENCIES if 200 <= s < 400)
    all_durations = sorted(d for _, _, d in LATENCIES)
    wall = STOP_AT - run_started

    report = {
        "base_url": BASE_URL,
        "vus": VUS,
        "duration_s": DURATION,
        "wall_s": round(wall, 1),
        "requests": total,
        "iterations": ITERATIONS[0],
        "req_per_s": round(total / wall, 2),
        "http_req_failed_rate": round(len(failures) / total, 5) if total else 1.0,
        "p50_ms": round(percentile(all_durations, 50) * 1000, 1),
        "p95_ms": round(percentile(all_durations, 95) * 1000, 1),
        "p99_ms": round(percentile(all_durations, 99) * 1000, 1),
        "ok_p95_ms": round(percentile(ok_durations, 95) * 1000, 1) if ok_durations else None,
    }

    print(json.dumps(report, indent=2))

    # RUNBOOK gates (smoke profile)
    gate_failed = report["http_req_failed_rate"] < 0.01
    gate_p95 = report["p95_ms"] < 500
    print(f"GATE http_req_failed<1%: {'PASS' if gate_failed else 'FAIL'} ({report['http_req_failed_rate']})")
    print(f"GATE p95<500ms: {'PASS' if gate_p95 else 'FAIL'} ({report['p95_ms']}ms)")
    sys.exit(0 if (gate_failed and gate_p95) else 2)


if __name__ == "__main__":
    main()
