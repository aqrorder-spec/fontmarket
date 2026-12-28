"""DOCS-SYNC-04 log lanes: redaction (AT-028, AT-034), retrieval states
(AT-025..027) and redirect safety (AT-029 — the token is never forwarded to an
untrusted host).
"""
import os
import sys
import unittest

BASE = os.path.dirname(os.path.abspath(__file__))
SRC = os.path.dirname(BASE)
sys.path.insert(0, SRC)

import github_api  # noqa: E402
import logs as logs_mod  # noqa: E402

TOKEN = "ghp_AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA"


class FakeTransport:
    def __init__(self, routes):
        self.routes = routes
        self.calls = []

    def __call__(self, method, url, headers, data=None):
        self.calls.append((method, url, dict(headers)))
        status, hdrs, body = self.routes[url]
        return status, hdrs, body


class Redaction(unittest.TestCase):
    def test_bearer_authorization_redacted(self):
        text = "Authorization: Bearer abcdef1234567890"
        red, counts = logs_mod.redact(text)
        self.assertNotIn("abcdef1234567890", red)
        self.assertIn("[REDACTED", red)
        self.assertGreater(counts.get("bearer_token", 0), 0)

    def test_basic_authorization_redacted(self):
        red, counts = logs_mod.redact("Authorization: Basic dXNlcjpwYXNz")
        self.assertNotIn("dXNlcjpwYXNz", red)
        self.assertGreater(counts.get("basic_auth", 0), 0)

    def test_aws_access_key_redacted(self):
        red, counts = logs_mod.redact("key=AKIAIOSFODNN7EXAMPLE")
        self.assertNotIn("AKIAIOSFODNN7EXAMPLE", red)
        self.assertGreater(counts.get("aws_access_key", 0), 0)

    def test_jwt_redacted(self):
        red, counts = logs_mod.redact("token=eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.dozjgNry45OK3aX_L--w29m6A")
        self.assertNotIn("eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9", red)
        self.assertGreater(counts.get("jwt", 0), 0)

    def test_github_pat_shapes_redacted(self):
        red, counts = logs_mod.redact("echo %s" % TOKEN)
        self.assertNotIn(TOKEN, red)
        red2, counts2 = logs_mod.redact("github_pat_11AAAAAA0123456789012345678901234567890123456")
        self.assertNotIn("github_pat_11AAAAAA0123456789012345678901234567890123456", red2)
        self.assertGreater(counts2.get("github_pat", 0), 0)

    def test_url_userinfo_redacted(self):
        red, counts = logs_mod.redact("curl https://user:secretpw@example.com/x")
        self.assertNotIn("secretpw", red)
        self.assertGreater(counts.get("url_userinfo", 0), 0)

    def test_secret_query_param_redacted(self):
        red, counts = logs_mod.redact("GET https://api.example.com/v1?token=supersecret123&x=1")
        self.assertNotIn("supersecret123", red)
        self.assertGreater(counts.get("secret_query_param", 0), 0)

    def test_private_key_block_redacted(self):
        text = "-----BEGIN RSA PRIVATE KEY-----\nMIIEowIB\n-----END RSA PRIVATE KEY-----"
        red, counts = logs_mod.redact(text)
        self.assertNotIn("MIIEowIB", red)
        self.assertGreater(counts.get("private_key_block", 0), 0)

    def test_connection_string_redacted(self):
        red, counts = logs_mod.redact("mysql://root:rootpw@127.0.0.1:3306/db")
        self.assertNotIn("rootpw", red)
        self.assertGreater(counts.get("connection_string", 0), 0)

    def test_github_secret_ref_redacted(self):
        red, counts = logs_mod.redact("env: ${{ secrets.QUAY_TOKEN }} printed")
        self.assertNotIn("secrets.QUAY_TOKEN", red)
        self.assertGreater(counts.get("github_secret_ref", 0), 0)

    def test_signed_url_redacted(self):
        red, counts = logs_mod.redact(
            "GET https://objects.githubusercontent.com/log?X-Amz-Signature=abc123def456&X-Amz-Algorithm=SHA")
        self.assertNotIn("abc123def456", red)
        self.assertGreater(counts.get("signed_url", 0), 0)

    def test_clean_text_is_untouched(self):
        text = "PHPUnit 2135 tests, 9707 assertions OK"
        red, counts = logs_mod.redact(text)
        self.assertEqual(red, text)
        self.assertEqual(sum(counts.values()), 0)

    def test_summarize_log_shape(self):
        text = "line1\nAuthorization: Bearer zzz\nline3\n"
        s = logs_mod.summarize_log(text)
        self.assertEqual(s["bytes"], len(text.encode()))
        self.assertEqual(s["redaction_count"], 1)
        self.assertEqual(len(s["sha256"]), 64)
        self.assertEqual(s["findings"][0]["pattern"], "bearer_token")
        self.assertNotIn("zzz", s["findings"][0]["sample"])

    def test_excerpts_are_bounded(self):
        line = "x" * 500 + " " + "Bearer tok_" + "A" * 40
        s = logs_mod.summarize_log(line)
        for f in s["findings"]:
            self.assertLessEqual(len(f["sample"]), 220)


class LogRetrieval(unittest.TestCase):
    BASE_URL = "https://api.github.com/repos/aqrorder-spec/fontmarket/actions/jobs/9/logs"

    def _api(self, status, headers=None, body=b""):
        fake = FakeTransport({self.BASE_URL: (status, headers or {}, body)})
        return github_api.GitHubAPI("aqrorder-spec/fontmarket", token=TOKEN, transport=fake), fake

    def test_read_state_for_exposed_log(self):
        api, fake = self._api(200, {}, b"2026-12-28T10:00:00Z step ok\n")
        out = api.get_job_log(9)
        self.assertEqual(out["state"], "READ")
        self.assertEqual(out["data"], b"2026-12-28T10:00:00Z step ok\n")

    def test_empty_log_is_empty_not_success(self):
        api, _ = self._api(200, {}, b"")
        self.assertEqual(api.get_job_log(9)["state"], "EMPTY")

    def test_404_is_unavailable(self):
        api, _ = self._api(404, {}, b'{"message":"Not Found"}')
        self.assertEqual(api.get_job_log(9)["state"], "UNAVAILABLE")

    def test_403_is_permission_denied(self):
        api, _ = self._api(403, {}, b'{"message":"forbidden"}')
        self.assertEqual(api.get_job_log(9)["state"], "PERMISSION_DENIED")

    def test_410_is_expired(self):
        api, _ = self._api(410, {}, b"")
        self.assertEqual(api.get_job_log(9)["state"], "EXPIRED")


class RedirectSafety(unittest.TestCase):
    API_URL = "https://api.github.com/repos/aqrorder-spec/fontmarket/actions/jobs/9/logs"

    def test_non_github_redirect_refused_token_never_forwarded(self):
        evil = "https://evil.example.invalid/logs/9"
        fake = FakeTransport({self.API_URL: (302, {"Location": evil}, b"")})
        api = github_api.GitHubAPI("aqrorder-spec/fontmarket", token=TOKEN, transport=fake)
        out = api.get_job_log(9)
        self.assertEqual(out["state"], "UNAVAILABLE")
        self.assertIsNotNone(out["warning"])
        self.assertIn("redirect", out["warning"].lower())
        self.assertEqual(len(fake.calls), 1)  # only the API call; the evil host never received anything

    def test_allowlisted_redirect_followed_without_token(self):
        good = "https://objects.githubusercontent.com/logs/9?sig=abc"
        fake = FakeTransport({self.API_URL: (302, {"Location": good}, b""),
                              good: (200, {}, b"log text\n")})
        api = github_api.GitHubAPI("aqrorder-spec/fontmarket", token=TOKEN, transport=fake)
        out = api.get_job_log(9)
        self.assertEqual(out["state"], "READ")
        self.assertEqual(out["data"], b"log text\n")
        second = fake.calls[1]
        self.assertNotIn("Authorization", second[2])  # no bearer to the blob host
        first = fake.calls[0]
        self.assertEqual(first[2].get("Authorization"), "Bearer " + TOKEN)

    def test_http_redirect_is_refused(self):
        bad = "http://objects.githubusercontent.com/logs/9"
        fake = FakeTransport({self.API_URL: (302, {"Location": bad}, b"")})
        api = github_api.GitHubAPI("aqrorder-spec/fontmarket", transport=fake)
        self.assertEqual(api.get_job_log(9)["state"], "UNAVAILABLE")


if __name__ == "__main__":
    unittest.main()
