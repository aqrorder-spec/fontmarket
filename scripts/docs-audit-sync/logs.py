"""Job-log retrieval states, parsing and redaction (work order §4.4).

Defense-in-depth redaction: eleven secret classes are scrubbed BEFORE any
excerpt enters JSON/Markdown output; the raw log never leaves memory. Raw logs
are neither uploaded nor committed (AT-034).
"""
import hashlib
import re

REDACTION_PATTERNS = [
    ("bearer_token",
     re.compile(r"(?i)\bauthorization[ \t]*:[ \t]*bearer[ \t]+[a-z0-9\-._~+/]+={0,2}")),
    ("basic_auth",
     re.compile(r"(?i)\bauthorization[ \t]*:[ \t]*basic[ \t]+[a-z0-9+/=]+")),
    ("aws_access_key", re.compile(r"\bAKIA[0-9A-Z]{16}\b")),
    ("jwt", re.compile(r"\beyJ[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}\b")),
    ("github_pat",
     re.compile(r"\b(?:gh[pousr]_[A-Za-z0-9]{16,}|github_pat_[A-Za-z0-9_]{16,})\b")),
    ("url_userinfo", re.compile(r"(?i)\bhttps?://[^/\s:@]+:[^\s@]+@")),
    ("secret_query_param",
     re.compile(r"(?i)[?&](?:password|passwd|secret|token|api_key|apikey|access_key|"
                r"signature|sig|client_secret)=[A-Za-z0-9%._~+\-]{6,}")),
    ("private_key_block",
     re.compile(r"-----BEGIN [A-Z ]*PRIVATE KEY-----[\s\S]*?-----END [A-Z ]*PRIVATE KEY-----")),
    ("connection_string",
     re.compile(r"(?i)\b(?:mysql|mariadb|mongodb|postgres(?:ql)?|redis|amqp)://\S+")),
    ("github_secret_ref", re.compile(r"\$\{\{\s*secrets\.[A-Za-z0-9_]+\s*\}\}")),
    ("signed_url",
     re.compile(r"(?i)\bhttps://\S*(?:X-Amz-Signature|Signature|sig)=\S+")),
]

REDACTED = "[REDACTED"


def redact(text):
    """Apply every pattern; return the sanitized text and per-pattern counts."""
    counts = {}
    for name, pattern in REDACTION_PATTERNS:
        matches = pattern.findall(text)
        if matches:
            counts[name] = len(matches)
            text = pattern.sub(REDACTED + ":" + name + "]", text)
    return text, counts


def _excerpt(line, maxlen=200):
    line = line.strip()
    if len(line) <= maxlen:
        return line
    return line[:maxlen] + "..."


def summarize_log(text):
    """Sanitized log summary: digest over the raw text, size, redaction stats,
    warnings and bounded redacted findings."""
    raw = text.encode("utf-8", "replace")
    redacted_text, counts = redact(text)
    findings = []
    for name, count in sorted(counts.items()):
        pattern = dict(REDACTION_PATTERNS)[name]
        m = pattern.search(text)
        sample = ""
        if m:
            start = text.rfind("\n", 0, m.start()) + 1
            end = text.find("\n", m.end())
            if end == -1:
                end = len(text)
            sample = _excerpt(redacted_text[start:end])
        findings.append({"pattern": name, "count": count, "sample": sample})
    warnings = []
    if len(raw) > 100 * 1024 * 1024:
        warnings.append("LOG_LIMIT_EXCEEDED")
    return {
        "sha256": hashlib.sha256(raw).hexdigest(),
        "bytes": len(raw),
        "redaction_count": sum(counts.values()),
        "warnings": warnings,
        "findings": findings,
    }
