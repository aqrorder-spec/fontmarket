"""JUnit/XML test-result parser (work order §4.5/§11.1): counts of tests,
assertions, failures, errors and skips from a JUnit artifact."""
import xml.etree.ElementTree as ET


def parse_junit(data):
    metrics = {}
    if not data:
        return {"parser_status": "MISSING_EVIDENCE", "metrics": metrics}
    try:
        root = ET.fromstring(data.decode("utf-8", "replace"))
    except (ET.ParseError, ValueError) as exc:
        return {"parser_status": "PARSER_WARNING", "metrics": {"error": str(exc)[:120]}}
    suites = [root] if root.tag in ("testsuites", "testsuite") else root.findall(".//testsuite")
    if not suites:
        return {"parser_status": "PARSER_WARNING",
                "metrics": {"error": "no testsuite elements", "root": root.tag}}
    totals = {}
    for suite in suites:
        for key in ("tests", "assertions", "failures", "errors", "skipped"):
            value = suite.get(key)
            if value is None:
                continue
            try:
                totals[key] = totals.get(key, 0) + int(value)
            except ValueError:
                continue
    metrics = {k: totals.get(k, 0) for k in ("tests", "assertions", "failures",
                                             "errors", "skipped")}
    return {"parser_status": "PARSED", "metrics": metrics}
