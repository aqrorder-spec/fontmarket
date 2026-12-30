"""CI workflow log parser (work order §11.1): suite counts, migration-gate
outcomes, composer-audit advisory count (record-only), frontend build marker.
Structured job/step metadata stays authoritative; log text is diagnostic
evidence at LOG_DERIVED confidence only.
"""
import re

REQUIRED_STEPS = ("Install dependencies", "Run tests")
# A required step is evidenced in a job log by EITHER its step name or its
# command marker (GitHub job logs echo run commands but not step names):
REQUIRED_STEP_MARKERS = {
    "Install dependencies": ("composer install",),
    "Run tests": ("vendor/bin/phpunit --testsuite Tests",),
}


def _stat_pairs(segment):
    out = {}
    for key in ("Tests", "Assertions", "Failures", "Errors", "Warnings", "Skipped"):
        m = re.search(r"%s:\s*(\d+)" % key, segment)
        if m:
            out[key] = int(m.group(1))
    return out


def parse(text):
    metrics = {
        "phpunit_tests": None,
        "phpunit_assertions": None,
        "phpunit_skipped": None,
        "phpunit_failures": None,
        "phpunit_errors": None,
        "security_tests": None,
        "security_assertions": None,
        "mysql_concurrency_tests": None,
        "mysql_concurrency_assertions": None,
        "commerce_e2e_tests": None,
        "commerce_e2e_assertions": None,
        "commerce_e2e_skipped": None,
        "migration_gate": None,
        "composer_audit_advisories": None,
        "composer_audit_record_only": True,
        "frontend_built": False,
        "missing_steps": [],
    }
    warnings = []
    if not text or not text.strip():
        warnings.append("missing_evidence")
        return {"parser": "ci", "confidence": "LOG_DERIVED", "metrics": metrics,
                "warnings": warnings}

    lines = text.splitlines()
    missing = []
    for step in REQUIRED_STEPS:
        markers = (step,) + REQUIRED_STEP_MARKERS.get(step, ())
        if not any(m in text for m in markers):
            missing.append(step)
    metrics["missing_steps"] = missing
    buckets = {"main": [], "security": [], "concurrency": [], "commerce": []}
    state = "main"
    for line in lines:
        if "CommerceE2E" in line:
            # WO Phase 4 suite: its own bucket so a release report can show
            # the journey explicitly (checked first: its log never re-enters
            # the other suites' markers).
            state = "commerce"
        elif ("Security harness suite" in line or "Security suite" in line
                or "--testsuite Security" in line):
            state = "security"
        elif ("concurrency suite" in line or "MysqlConcurrency" in line):
            state = "concurrency"
        elif ("Run tests" in line or "--testsuite Tests" in line) and "Frontend" not in line:
            state = "main"
        buckets[state].append(line)

    def bucket_stats(key):
        text_ = "\n".join(buckets[key])
        stats = _stat_pairs(text_)
        m = re.search(r"OK \((\d+) tests?,\s*(\d+) assertions?\)", text_)
        if m:
            stats.setdefault("Tests", int(m.group(1)))
            stats.setdefault("Assertions", int(m.group(2)))
        return stats

    main = bucket_stats("main")
    metrics["phpunit_tests"] = main.get("Tests")
    metrics["phpunit_assertions"] = main.get("Assertions")
    metrics["phpunit_skipped"] = main.get("Skipped")
    metrics["phpunit_failures"] = main.get("Failures")
    metrics["phpunit_errors"] = main.get("Errors")
    sec = bucket_stats("security")
    metrics["security_tests"] = sec.get("Tests")
    metrics["security_assertions"] = sec.get("Assertions")
    conc = bucket_stats("concurrency")
    metrics["mysql_concurrency_tests"] = conc.get("Tests")
    metrics["mysql_concurrency_assertions"] = conc.get("Assertions")
    com = bucket_stats("commerce")
    metrics["commerce_e2e_tests"] = com.get("Tests")
    metrics["commerce_e2e_assertions"] = com.get("Assertions")
    metrics["commerce_e2e_skipped"] = com.get("Skipped")

    gates = re.findall(r"migrations:gate[^\\n]*?(PASSED|FAILED)", text)
    if gates:
        metrics["migration_gate"] = "PASSED" if all(g == "PASSED" for g in gates) else "FAILED"

    if re.search(r"No advisories found", text, re.I):
        metrics["composer_audit_advisories"] = 0
    else:
        m = re.search(r"(\d+)\s+packages?\s+found with advisories", text, re.I)
        if m:
            metrics["composer_audit_advisories"] = int(m.group(1))
        else:
            m = re.search(r"composer-audit exit status:\s*(\d+)", text)
            if m:
                # record-only lane: composer exit 0 == zero advisories found
                metrics["composer_audit_advisories"] = 0 if m.group(1) == "0" else None
    if re.search(r"built in\b", text) and re.search(r"\bvite\b", text, re.I):
        metrics["frontend_built"] = True
    return {"parser": "ci", "confidence": "LOG_DERIVED", "metrics": metrics,
            "warnings": warnings}
