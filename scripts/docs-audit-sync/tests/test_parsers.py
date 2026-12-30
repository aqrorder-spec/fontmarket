"""DOCS-SYNC-05 parser lanes: success/failure/skipped/malformed/missing evidence
for the CI, Schema Contract, HARN-09, JUnit and generic parsers
(AT-035..AT-042).
"""
import os
import sys
import unittest

BASE = os.path.dirname(os.path.abspath(__file__))
SRC = os.path.dirname(BASE)
sys.path.insert(0, SRC)
FIX = os.path.join(BASE, "fixtures")

import parsers.ci as p_ci  # noqa: E402
import parsers.generic as p_generic  # noqa: E402
import parsers.harness_harn09 as p_harn  # noqa: E402
import parsers.phpunit as p_phpunit  # noqa: E402
import parsers.schema_contract as p_schema  # noqa: E402

CI_SUCCESS = """\
Setup PHP 8.4
Install dependencies OK
Migration gate — inventory
migrations:gate inventory: PASSED
Run tests
OK (2135 tests, 9707 assertions)
Tests: 2135, Assertions: 9707, Skipped: 37.
Security harness suite
OK (260 tests, 834 assertions)
MySQL 8.4 concurrency suite
OK (37 tests, 2293 assertions)
CommerceE2E suite
vendor/bin/phpunit --testsuite CommerceE2E
OK, but some tests were skipped!
Tests: 22, Assertions: 570, Skipped: 2.
Dependency advisories — composer audit
composer audit: No advisories found
Frontend build
vite v6.0.0 building for production
✓ built in 12.5s
"""


class CiParser(unittest.TestCase):
    def test_success_metrics_extracted(self):
        m = p_ci.parse(CI_SUCCESS)
        self.assertEqual(m["metrics"]["phpunit_tests"], 2135)
        self.assertEqual(m["metrics"]["phpunit_assertions"], 9707)
        self.assertEqual(m["metrics"]["phpunit_skipped"], 37)
        self.assertEqual(m["metrics"]["security_tests"], 260)
        self.assertEqual(m["metrics"]["mysql_concurrency_tests"], 37)
        self.assertEqual(m["metrics"]["composer_audit_advisories"], 0)
        self.assertEqual(m["metrics"]["frontend_built"], True)
        self.assertEqual(m["confidence"], "LOG_DERIVED")

    def test_commerce_e2e_bucket_is_its_own(self):
        # WO Phase 4: the CommerceE2E counts are collected on their own and
        # never leak into the concurrency bucket that precedes them.
        m = p_ci.parse(CI_SUCCESS)["metrics"]
        self.assertEqual(m["commerce_e2e_tests"], 22)
        self.assertEqual(m["commerce_e2e_assertions"], 570)
        self.assertEqual(m["commerce_e2e_skipped"], 2)
        self.assertEqual(m["mysql_concurrency_tests"], 37)
        self.assertEqual(m["mysql_concurrency_assertions"], 2293)

    def test_commerce_e2e_absent_leaves_metrics_none(self):
        text = CI_SUCCESS.replace(
            "CommerceE2E suite\nvendor/bin/phpunit --testsuite CommerceE2E\n"
            "OK, but some tests were skipped!\nTests: 22, Assertions: 570, Skipped: 2.\n", "")
        m = p_ci.parse(text)["metrics"]
        self.assertIsNone(m["commerce_e2e_tests"])
        self.assertEqual(m["mysql_concurrency_tests"], 37)

    def test_required_steps_present(self):
        m = p_ci.parse(CI_SUCCESS)
        self.assertEqual(m["metrics"]["missing_steps"], [])

    def test_missing_run_tests_step_is_missing_step(self):
        text = CI_SUCCESS.replace("Run tests\n", "")
        m = p_ci.parse(text)
        self.assertEqual(m["metrics"]["missing_steps"], ["Run tests"])

    def test_composer_audit_advisories_record_only(self):
        text = CI_SUCCESS.replace(
            "composer audit: No advisories found",
            "composer audit: 2 packages found with advisories")
        m = p_ci.parse(text)
        self.assertEqual(m["metrics"]["composer_audit_advisories"], 2)
        self.assertEqual(m["metrics"]["composer_audit_record_only"], True)

    def test_failure_lines_captured(self):
        text = CI_SUCCESS.replace("OK (2135 tests, 9707 assertions)",
                                  "FAILURES!\nTests: 2135, Assertions: 9707, Failures: 3.")
        m = p_ci.parse(text)
        self.assertEqual(m["metrics"]["phpunit_failures"], 3)

    def test_empty_log_is_missing_evidence(self):
        m = p_ci.parse("")
        self.assertIn("missing_evidence", m["warnings"])


class SchemaParser(unittest.TestCase):
    def test_parity_pass(self):
        m = p_schema.parse(
            "MySQL 8.4 schema contract PASS\nMariaDB 11.4 schema contract PASS\n"
            "schema parity: PASS (0 differences)\nmigration inventory: 41 migrations\n")
        self.assertEqual(m["metrics"]["mysql_contract"], "PASS")
        self.assertEqual(m["metrics"]["mariadb_contract"], "PASS")
        self.assertEqual(m["metrics"]["parity"], "PASS")
        self.assertEqual(m["metrics"]["migrations_count"], 41)

    def test_one_engine_fail_is_parity_failure(self):
        m = p_schema.parse(
            "MySQL 8.4 schema contract PASS\nMariaDB 11.4 schema contract FAIL\n"
            "schema parity: FAIL (3 differences)\n")
        self.assertEqual(m["metrics"]["mariadb_contract"], "FAIL")
        self.assertEqual(m["metrics"]["parity"], "FAIL")

    def test_missing_parity_is_missing_evidence(self):
        m = p_schema.parse("some unrelated output\n")
        self.assertIn("missing_evidence", m["warnings"])


class HarnessParser(unittest.TestCase):
    def test_static_only_runtime_blocked(self):
        m = p_harn.parse(
            "[harn09] compose-contract assertions PASS\n"
            "[harn09] registry access: denied\n"
            "[harn09] matrix skipped: REGISTRY_ACCESS_DENIED\n"
            "runtime-status: BLOCKED\n"
            "release_gate: OPEN\n"
            "H11-T06 classifier and failure fixtures: FIXED-CI / AGENT-SIDE COMPLETE\n")
        self.assertEqual(m["metrics"]["static"], "PASS")
        self.assertEqual(m["metrics"]["registry_access"], "denied")
        self.assertEqual(m["metrics"]["matrix_state"], "BLOCKED")
        self.assertEqual(m["metrics"]["release_gate"], "OPEN")
        self.assertEqual(m["metrics"]["disposition"], "STATIC_ONLY_RUNTIME_BLOCKED")
        self.assertEqual(m["metrics"]["h11_classifier"], "FIXED-CI")

    def test_live_matrix_runs_is_runtime_evidence(self):
        m = p_harn.parse(
            "[harn09] compose-contract assertions PASS\n"
            "[harn09] registry access: granted-anonymous\n"
            "runtime-status: EXECUTED\n"
            "release_gate: OPEN\n")
        self.assertEqual(m["metrics"]["disposition"], "RUNTIME_EVIDENCE")

    def test_static_fail_is_static_fail_not_blocked(self):
        m = p_harn.parse("[harn09] compose-contract assertions FAIL\n")
        self.assertEqual(m["metrics"]["static"], "FAIL")
        self.assertEqual(m["metrics"]["disposition"], "STATIC_FAIL")

    def test_disposition_vocabulary_never_closed(self):
        for text in ("[harn09] compose-contract assertions PASS\n",
                     "[harn09] compose-contract assertions PASS\n[harn09] registry access: denied\n"):
            m = p_harn.parse(text)
            self.assertNotIn("CLOSED", m["metrics"].get("disposition", ""))
            self.assertNotEqual(m["metrics"].get("release_gate"), "CLOSED")


class JunitParser(unittest.TestCase):
    def test_junit_counts(self):
        m = p_phpunit.parse_junit(
            b'<?xml version="1.0"?><testsuites tests="10" assertions="40" failures="1" errors="0" skipped="2">'
            b'<testsuite name="T" tests="10" assertions="40" failures="1" errors="0" skipped="2"/></testsuites>')
        self.assertEqual(m["parser_status"], "PARSED")
        self.assertEqual(m["metrics"]["tests"], 10)
        self.assertEqual(m["metrics"]["assertions"], 40)
        self.assertEqual(m["metrics"]["failures"], 1)
        self.assertEqual(m["metrics"]["skipped"], 2)

    def test_malformed_junit_is_parser_warning(self):
        m = p_phpunit.parse_junit(b"<not-xml")
        self.assertEqual(m["parser_status"], "PARSER_WARNING")

    def test_empty_junit_is_missing_evidence(self):
        m = p_phpunit.parse_junit(b"")
        self.assertEqual(m["parser_status"], "MISSING_EVIDENCE")


class GenericParser(unittest.TestCase):
    def test_generic_is_classification_only(self):
        m = p_generic.parse("anything at all\n")
        self.assertEqual(m["parser"], "generic")
        self.assertEqual(m["confidence"], "NONE")
        self.assertNotIn("metrics", m)


if __name__ == "__main__":
    unittest.main()
