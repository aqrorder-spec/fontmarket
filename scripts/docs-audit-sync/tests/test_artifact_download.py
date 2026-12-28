"""DOCS-SYNC-04 artifact inventory/download lanes: AT-030 (parsed with provenance),
AT-032 (expired/missing exact status, never empty-success), AT-033 (size limits).
"""
import json
import os
import sys
import unittest

BASE = os.path.dirname(os.path.abspath(__file__))
SRC = os.path.dirname(BASE)
sys.path.insert(0, SRC)

import github_api  # noqa: E402


class FakeTransport:
    def __init__(self, routes):
        self.routes = routes
        self.calls = []

    def __call__(self, method, url, headers, data=None):
        self.calls.append((method, url, dict(headers)))
        status, hdrs, body = self.routes[url]
        return status, hdrs, body


class ArtifactRetrieval(unittest.TestCase):
    LIST_URL = "https://api.github.com/repos/aqrorder-spec/fontmarket/actions/runs/55/artifacts?per_page=100&page=1"
    DL_URL = "https://api.github.com/repos/aqrorder-spec/fontmarket/actions/artifacts/77/zip"
    GOOD_BLOB = "https://productionresultssa0.blob.core.windows.net/containers/77?sig=x"

    def _list(self, artifacts):
        fake = FakeTransport({self.LIST_URL: (200, {},
                         json.dumps({"total_count": len(artifacts), "artifacts": artifacts}).encode())})
        api = github_api.GitHubAPI("aqrorder-spec/fontmarket", transport=fake)
        return api.list_artifacts(55)

    def test_unexpired_artifact_download_state_read(self):
        fake = FakeTransport({
            self.DL_URL: (302, {"Location": self.GOOD_BLOB}, b""),
            self.GOOD_BLOB: (200, {}, b"PK-fake-bytes"),
        })
        api = github_api.GitHubAPI("aqrorder-spec/fontmarket", token="t0k", transport=fake)
        out = api.download_artifact(77)
        self.assertEqual(out["state"], "READ")
        self.assertEqual(out["data"], b"PK-fake-bytes")
        self.assertNotIn("Authorization", fake.calls[1][2])

    def test_expired_artifact_is_expired_never_empty_success(self):
        arts = [{"id": 78, "name": "old-evidence", "expired": True, "size_in_bytes": 10}]
        out = self._list(arts)
        self.assertEqual(out["artifacts"][0]["expired"], True)
        fake = FakeTransport({self.DL_URL: (410, {}, b"")})
        api = github_api.GitHubAPI("aqrorder-spec/fontmarket", transport=fake)
        dl = api.download_artifact(77)
        self.assertIn(dl["state"], ("EXPIRED", "UNAVAILABLE"))
        self.assertIsNone(dl["data"])

    def test_oversized_artifact_hits_limit_before_download(self):
        api_cls = github_api.GitHubAPI
        limits = dict(github_api.DEFAULT_LIMITS)
        limits["max_artifact_compressed_bytes"] = 10
        fake = FakeTransport({self.DL_URL: (302, {"Location": self.GOOD_BLOB}, b""),
                               self.GOOD_BLOB: (200, {}, b"x" * 100)})
        api = api_cls("aqrorder-spec/fontmarket", transport=fake)
        out = api.download_artifact(77, declared_size=100, limits=limits)
        self.assertEqual(out["state"], "LIMIT_EXCEEDED")
        self.assertIsNone(out["data"])

    def test_download_permission_denied_recorded(self):
        fake = FakeTransport({self.DL_URL: (403, {}, b'{"message":"no"}')})
        api = github_api.GitHubAPI("aqrorder-spec/fontmarket", transport=fake)
        self.assertEqual(api.download_artifact(77)["state"], "PERMISSION_DENIED")


if __name__ == "__main__":
    unittest.main()
