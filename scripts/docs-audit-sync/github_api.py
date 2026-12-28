"""Read-only GitHub Actions API client (work order §4.2–§4.5, §13).

Standard library only. The token is attached exclusively to api.github.com
requests; 302 redirects are validated against GitHub's documented download
hosts and followed WITHOUT credentials. API failures produce structured error
categories — never a silent partial success.
"""
import json
import os
import re
import time
import urllib.error
import urllib.parse
import urllib.request

DEFAULT_LIMITS = {
    "max_artifact_compressed_bytes": 100 * 1024 * 1024,
    "max_run_expanded_bytes": 500 * 1024 * 1024,
    "max_zip_entries": 10000,
    "max_text_file_bytes": 20 * 1024 * 1024,
    "max_log_bytes_per_run": 100 * 1024 * 1024,
    "max_compression_ratio": 100,
}

ALLOWED_REDIRECT_SUFFIXES = ("api.github.com", "github.com",
                             "githubusercontent.com", "blob.core.windows.net")

LOG_STATES = ("READ", "EMPTY", "UNAVAILABLE", "EXPIRED", "PERMISSION_DENIED",
              "NOT_APPLICABLE")


class ApiError(Exception):
    def __init__(self, message, category, status=None):
        super().__init__(message)
        self.category = category
        self.status = status


def _redirect_host_allowed(url):
    try:
        parsed = urllib.parse.urlsplit(url)
    except ValueError:
        return False, "unparseable redirect URL"
    if parsed.scheme != "https":
        return False, "non-https redirect refused"
    host = (parsed.hostname or "").lower()
    for suffix in ALLOWED_REDIRECT_SUFFIXES:
        if host == suffix or host.endswith("." + suffix):
            return True, ""
    return False, "redirect host not allowlisted: %s" % host


def _error_category(status, body):
    text = (body or b"").decode("utf-8", "replace")
    if status == 403 and "rate limit" in text.lower():
        return "RATE_LIMITED"
    if status == 403:
        return "PERMISSION_DENIED"
    if status == 404:
        return "NOT_FOUND"
    if status == 410:
        return "GONE"
    if 500 <= status < 600:
        return "SERVER_ERROR"
    return "HTTP_ERROR"


class _NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None


class GitHubAPI:
    def __init__(self, repository, token=None, transport=None, timeout=60,
                 retries=2, max_pages=50):
        self.repository = repository
        self.base = "https://api.github.com"
        self.token = token
        self.timeout = timeout
        self.retries = retries
        self.max_pages = max_pages
        self._transport = transport or self._urllib_transport

    # ------------------------------------------------------------ transport
    def _urllib_transport(self, method, url, headers, data=None):
        req = urllib.request.Request(url, data=data, method=method)
        for k, v in headers.items():
            req.add_header(k, v)
        opener = urllib.request.build_opener(_NoRedirect)
        try:
            with opener.open(req, timeout=self.timeout) as resp:
                return resp.status, dict(resp.headers), resp.read()
        except urllib.error.HTTPError as exc:
            return exc.code, dict(exc.headers or {}), exc.read()

    def _call(self, url, auth=True):
        headers = {
            "Accept": "application/vnd.github+json",
            "X-GitHub-Api-Version": "2022-11-28",
            "User-Agent": "docs-audit-sync/1.0 (+report-only)",
        }
        if self.token and auth:
            headers["Authorization"] = "Bearer " + self.token
        attempt = 0
        while True:
            status, hdrs, body = self._transport("GET", url, headers)
            if 500 <= status < 600 and attempt < self.retries:
                attempt += 1
                time.sleep(min(attempt, 3))
                continue
            return status, hdrs, body

    def _fetch_blob(self, location):
        """Fetch a redirect target WITHOUT the token, after host validation."""
        ok, reason = _redirect_host_allowed(location)
        if not ok:
            return None, None, reason
        status, _, body = self._transport("GET", location, {"User-Agent": "docs-audit-sync/1.0"})
        if status != 200:
            return None, None, "blob fetch status %s" % status
        return status, body, None

    # ------------------------------------------------------------ pagination
    def _paginate(self, path, item_key, params=None):
        url = "%s/repos/%s%s?%s" % (self.base, self.repository, path,
                                    urllib.parse.urlencode(params or {}))
        items, pages, total, error = [], 0, 0, None
        current = url
        for _ in range(self.max_pages):
            try:
                status, hdrs, body = self._call(current)
            except Exception as exc:  # network-level failure
                return {"items_key": item_key, item_key: [], "pages": pages,
                        "total": total, "error": {"category": "NETWORK_ERROR",
                                                   "message": str(exc)}, "complete": False}
            if status != 200:
                category = _error_category(status, body)
                return {item_key: [], "pages": pages, "total": total,
                        "error": {"category": category, "status": status,
                                  "message": (body or b"")[:200].decode("utf-8", "replace")},
                        "complete": False}
            try:
                data = json.loads(body.decode("utf-8", "replace"))
            except ValueError:
                return {item_key: [], "pages": pages, "total": total,
                        "error": {"category": "PARSE_ERROR", "message": "non-JSON response"},
                        "complete": False}
            items.extend(data.get(item_key, []))
            pages += 1
            total = data.get("total_count", total)
            nxt = self._link_next(hdrs)
            if nxt:
                current = nxt
                continue
            if len(data.get(item_key, [])) == 100:
                parsed = urllib.parse.urlsplit(current)
                q = urllib.parse.parse_qs(parsed.query)
                page = int(q.get("page", ["1"])[0]) + 1
                base = current.split("?")[0]
                current = "%s?%s" % (base, urllib.parse.urlencode(
                    {k: v[0] for k, v in q.items()} | {"page": str(page)}))
                continue
            break
        return {item_key: items, "pages": pages, "total": total, "error": None,
                "complete": True}

    @staticmethod
    def _link_next(headers):
        link = headers.get("Link") or headers.get("link")
        if not link:
            return None
        m = re.search(r'<([^>]+)>;\s*rel="next"', link)
        return m.group(1) if m else None

    # ------------------------------------------------------------ endpoints
    def list_runs(self, head_sha):
        out = self._paginate("/actions/runs", "workflow_runs",
                             {"head_sha": head_sha, "per_page": 100, "page": 1})
        out["runs"] = out.pop("workflow_runs", [])
        return out

    def list_jobs(self, run_id, attempt):
        return self._paginate("/actions/runs/%s/attempts/%s/jobs" % (run_id, attempt),
                              "jobs", {"per_page": 100, "page": 1})

    def list_artifacts(self, run_id):
        return self._paginate("/actions/runs/%s/artifacts" % run_id, "artifacts",
                              {"per_page": 100, "page": 1})

    def get_job_log(self, job_id):
        url = "%s/repos/%s/actions/jobs/%s/logs" % (self.base, self.repository, job_id)
        status, hdrs, body = self._call(url)
        if status == 302:
            location = hdrs.get("Location") or hdrs.get("location")
            if not location:
                return {"state": "UNAVAILABLE", "data": None,
                        "warning": "redirect without Location header"}
            ok, reason = _redirect_host_allowed(location)
            if not ok:
                return {"state": "UNAVAILABLE", "data": None, "warning": reason}
            _, blob, err = self._fetch_blob(location)
            if blob is None:
                return {"state": "UNAVAILABLE", "data": None,
                        "warning": err or "blob fetch failed"}
            return {"state": ("READ" if blob else "EMPTY"), "data": blob, "warning": None}
        if status == 200:
            return {"state": ("READ" if body else "EMPTY"), "data": body, "warning": None}
        if status == 410:
            return {"state": "EXPIRED", "data": None, "warning": "410 gone"}
        if status == 403:
            return {"state": "PERMISSION_DENIED", "data": None, "warning": "403 forbidden"}
        if status == 404:
            return {"state": "UNAVAILABLE", "data": None, "warning": "404 not found"}
        return {"state": "UNAVAILABLE", "data": None,
                "warning": "unexpected status %s" % status}

    def download_artifact(self, artifact_id, declared_size=None, limits=None):
        limits = limits or DEFAULT_LIMITS
        if declared_size is not None and declared_size > limits["max_artifact_compressed_bytes"]:
            return {"state": "LIMIT_EXCEEDED", "data": None,
                    "warning": "declared artifact size %s exceeds cap %s" %
                               (declared_size, limits["max_artifact_compressed_bytes"])}
        url = "%s/repos/%s/actions/artifacts/%s/zip" % (self.base, self.repository, artifact_id)
        status, hdrs, body = self._call(url)
        if status == 302:
            location = hdrs.get("Location") or hdrs.get("location")
            ok, reason = _redirect_host_allowed(location or "")
            if not ok:
                return {"state": "UNAVAILABLE", "data": None, "warning": reason}
            _, blob, err = self._fetch_blob(location)
            if blob is None:
                return {"state": "UNAVAILABLE", "data": None, "warning": err}
            body = blob
            status = 200
        if status == 200:
            if len(body) > limits["max_artifact_compressed_bytes"]:
                return {"state": "LIMIT_EXCEEDED", "data": None,
                        "warning": "artifact bytes %s exceed cap" % len(body)}
            return {"state": "READ", "data": body, "warning": None}
        if status == 410:
            return {"state": "EXPIRED", "data": None, "warning": "410 gone"}
        if status == 403:
            return {"state": "PERMISSION_DENIED", "data": None, "warning": "403 forbidden"}
        return {"state": "UNAVAILABLE", "data": None,
                "warning": "unexpected status %s" % status}


def token_from_env():
    return os.environ.get("GH_TOKEN") or os.environ.get("GITHUB_TOKEN")
