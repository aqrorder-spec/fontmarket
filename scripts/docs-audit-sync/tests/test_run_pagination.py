"""DOCS-SYNC-04 collector lanes: run discovery pagination, attempts, API failure.

Covers AT-016 (>100 runs across pages, no truncation), AT-017 (all workflows of one
SHA in one index), AT-019 (latest attempt jobs endpoint), AT-024 (API failure ->
BLOCKED_COLLECTION with exact error category, never a false current status).
"""
import json
import os
import sys
import unittest

BASE = os.path.dirname(os.path.abspath(__file__))
SRC = os.path.dirname(BASE)
sys.path.insert(0, SRC)

import github_api  # noqa: E402


def mkrun(i, sha=None):
    return {"id": i, "name": "CI", "event": "push", "status": "completed",
            "conclusion": "success", "head_sha": sha or ("a" * 40),
            "head_branch": "main", "run_attempt": 1}


class FakeTransport:
    def __init__(self, routes):
        self.routes = routes      # url -> (status, headers, body_bytes)
        self.calls = []

    def __call__(self, method, url, headers, data=None):
        self.calls.append((method, url, dict(headers)))
        status, hdrs, body = self.routes[url]
        return status, hdrs, body


class Pagination(unittest.TestCase):
    def test_all_pages_fetched_no_truncation(self):
        runs = [mkrun(i) for i in range(102)]
        page1_body = json.dumps({"total_count": 102, "workflow_runs": runs[:100]}).encode()
        page2_body = json.dumps({"total_count": 102, "workflow_runs": runs[100:]}).encode()
        url1 = "https://api.github.com/repos/aqrorder-spec/fontmarket/actions/runs?head_sha=" + "a" * 40 + "&per_page=100&page=1"
        url2 = "https://api.github.com/repos/aqrorder-spec/fontmarket/actions/runs?head_sha=" + "a" * 40 + "&per_page=100&page=2"
        fake = FakeTransport({url1: (200, {"Link": '<%s>; rel="next"' % url2}, page1_body),
                              url2: (200, {}, page2_body)})
        api = github_api.GitHubAPI("aqrorder-spec/fontmarket", transport=fake)
        out = api.list_runs("a" * 40)
        self.assertIsNone(out["error"])
        self.assertEqual(len(out["runs"]), 102)
        self.assertEqual(out["pages"], 2)
        self.assertEqual(out["total"], 102)
        self.assertEqual(len(fake.calls), 2)

    def test_jobs_use_latest_attempt_endpoint(self):
        body = json.dumps({"total_count": 1, "jobs": [{"id": 7, "name": "tests",
                                                        "status": "completed", "conclusion": "success",
                                                        "steps": []}]}).encode()
        url = "https://api.github.com/repos/aqrorder-spec/fontmarket/actions/runs/55/attempts/2/jobs?per_page=100&page=1"
        fake = FakeTransport({url: (200, {}, body)})
        api = github_api.GitHubAPI("aqrorder-spec/fontmarket", transport=fake)
        out = api.list_jobs(55, 2)
        self.assertIsNone(out["error"])
        self.assertEqual(out["jobs"][0]["id"], 7)
        self.assertIn("/attempts/2/jobs", fake.calls[0][1])

    def test_artifacts_paginated(self):
        arts = [{"id": i, "name": "a%d" % i, "expired": False} for i in range(3)]
        url = "https://api.github.com/repos/aqrorder-spec/fontmarket/actions/runs/55/artifacts?per_page=100&page=1"
        fake = FakeTransport({url: (200, {}, json.dumps({"total_count": 3, "artifacts": arts}).encode())})
        api = github_api.GitHubAPI("aqrorder-spec/fontmarket", transport=fake)
        out = api.list_artifacts(55)
        self.assertEqual(len(out["artifacts"]), 3)


class ApiFailures(unittest.TestCase):
    def test_rate_limited_is_error_never_partial_complete(self):
        url = "https://api.github.com/repos/aqrorder-spec/fontmarket/actions/runs?head_sha=" + "a" * 40 + "&per_page=100&page=1"
        fake = FakeTransport({url: (403, {}, json.dumps({"message": "API rate limit exceeded"}).encode())})
        api = github_api.GitHubAPI("aqrorder-spec/fontmarket", transport=fake)
        out = api.list_runs("a" * 40)
        self.assertIsNotNone(out["error"])
        self.assertEqual(out["error"]["category"], "RATE_LIMITED")
        self.assertEqual(out["runs"], [])
        self.assertFalse(out.get("complete", False))

    def test_permission_denied_category(self):
        url = "https://api.github.com/repos/aqrorder-spec/fontmarket/actions/runs?head_sha=" + "a" * 40 + "&per_page=100&page=1"
        fake = FakeTransport({url: (403, {}, b'{"message":"Resource not accessible"}')})
        api = github_api.GitHubAPI("aqrorder-spec/fontmarket", transport=fake)
        out = api.list_runs("a" * 40)
        self.assertEqual(out["error"]["category"], "PERMISSION_DENIED")

    def test_server_error_retried_then_reported(self):
        url = "https://api.github.com/repos/aqrorder-spec/fontmarket/actions/runs?head_sha=" + "a" * 40 + "&per_page=100&page=1"
        fake = FakeTransport({url: (503, {}, b"server error")})
        api = github_api.GitHubAPI("aqrorder-spec/fontmarket", transport=fake, retries=1)
        out = api.list_runs("a" * 40)
        self.assertEqual(out["error"]["category"], "SERVER_ERROR")
        self.assertEqual(len(fake.calls), 2)  # retried once then reported

    def test_multiple_workflows_same_sha_indexed_together(self):
        runs = [mkrun(1), mkrun(2), mkrun(3)]
        runs[1]["name"] = "Harness HARN-09 (MinIO healthcheck proof)"
        runs[2]["name"] = "Schema Contract Matrix"
        url = "https://api.github.com/repos/aqrorder-spec/fontmarket/actions/runs?head_sha=" + "a" * 40 + "&per_page=100&page=1"
        fake = FakeTransport({url: (200, {}, json.dumps({"total_count": 3, "workflow_runs": runs}).encode())})
        api = github_api.GitHubAPI("aqrorder-spec/fontmarket", transport=fake)
        out = api.list_runs("a" * 40)
        self.assertEqual({r["name"] for r in out["runs"]},
                         {"CI", "Harness HARN-09 (MinIO healthcheck proof)", "Schema Contract Matrix"})


if __name__ == "__main__":
    unittest.main()
