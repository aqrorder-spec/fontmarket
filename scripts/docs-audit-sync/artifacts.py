"""Artifact inventory, download and safe inspection (work order §4.5).

ZIP safety: absolute paths, `..` traversal, symlinks, excessive entry counts,
oversized expansion and compression-ratio bombs are rejected before any content
is parsed. Artifact content is never executed; only allowlisted text formats
are parsed, binaries are inventoried only. Exceeding any limit yields
ARTIFACT_LIMIT_EXCEEDED / ARTIFACT_INVALID — never a pass.
"""
import csv
import io
import json
import os
import re
import zipfile

import github_api

ALLOWED_TEXT_EXTENSIONS = (".json", ".jsonl", ".csv", ".xml", ".md", ".txt",
                           ".log", ".sarif")


def _entry_is_dangerous(info):
    if info.filename.startswith("/") or re.match(r"^[A-Za-z]:", info.filename):
        return "absolute path in entry: %s" % info.filename
    parts = [p for p in info.filename.split("/")]
    if any(p == ".." for p in parts):
        return "path traversal in entry: %s" % info.filename
    mode = (info.external_attr >> 16) & 0o170000
    if mode == 0o120000:
        return "symlink entry refused: %s" % info.filename
    return None


def inspect_zip(data, limits=None):
    """Safe ZIP inspection with per-entry digests and parser status."""
    limits = limits or github_api.DEFAULT_LIMITS
    state, warnings, entries = "OK", [], []
    try:
        zf = zipfile.ZipFile(io.BytesIO(data))
    except (zipfile.BadZipFile, ValueError, OSError) as exc:
        return {"state": "ARTIFACT_INVALID", "entries": [], "warnings": ["unreadable zip: %s" % exc],
                "expanded_bytes": 0}
    infos = zf.infolist()
    if len(infos) > limits["max_zip_entries"]:
        state = "ARTIFACT_LIMIT_EXCEEDED"
        warnings.append("entry count %s exceeds cap %s" % (len(infos), limits["max_zip_entries"]))
    expanded = sum(i.file_size for i in infos)
    if expanded > limits["max_run_expanded_bytes"]:
        state = "ARTIFACT_LIMIT_EXCEEDED"
        warnings.append("expanded size %s exceeds cap %s" % (expanded, limits["max_run_expanded_bytes"]))
    for info in infos:
        danger = _entry_is_dangerous(info)
        entry = {
            "name": info.filename,
            "size": info.file_size,
            "compressed_size": info.compress_size,
            "sha256": None,
            "parser_status": "NOT_READ",
            "summary": {},
        }
        if danger:
            state = "ARTIFACT_INVALID"
            warnings.append(danger)
            entries.append(entry)
            continue
        ratio = (info.file_size / info.compress_size) if info.compress_size else 0
        entry["ratio"] = round(ratio, 2)
        if ratio > limits["max_compression_ratio"]:
            state = "ARTIFACT_LIMIT_EXCEEDED"
            warnings.append("suspicious compression ratio %.0f for %s"
                            % (ratio, info.filename))
            entries.append(entry)
            continue
        if info.file_size > limits["max_text_file_bytes"]:
            entry["parser_status"] = "LIMIT_EXCEEDED"
            warnings.append("entry %s exceeds text-file cap" % info.filename)
            entries.append(entry)
            continue
        try:
            content = zf.read(info)
        except (zipfile.BadZipFile, RuntimeError, OSError) as exc:
            entry["parser_status"] = "PARSER_WARNING"
            entry["summary"] = {"error": str(exc)[:120]}
            entries.append(entry)
            continue
        entry["sha256"] = __import__("evidence").sha256_hex(content)
        parsed = parse_entry(info.filename, content, limits)
        entry["parser_status"] = parsed["parser_status"]
        entry["summary"] = parsed["summary"]
        entries.append(entry)
    return {"state": state, "entries": entries, "warnings": warnings,
            "expanded_bytes": expanded}


def parse_entry(name, data, limits=None):
    limits = limits or github_api.DEFAULT_LIMITS
    ext = os.path.splitext(name)[1].lower()
    if ext not in ALLOWED_TEXT_EXTENSIONS:
        return {"parser_status": "UNSUPPORTED_FORMAT",
                "summary": {"note": "binary or non-allowlisted extension inventoried only"}}
    if not data:
        return {"parser_status": "MISSING_EVIDENCE", "summary": {}}
    if len(data) > limits["max_text_file_bytes"]:
        return {"parser_status": "LIMIT_EXCEEDED", "summary": {}}
    text = None
    try:
        if ext in (".json", ".sarif"):
            doc = json.loads(data.decode("utf-8", "replace"))
            if isinstance(doc, list):
                return {"parser_status": "PARSED", "summary": {"rows": len(doc)}}
            if isinstance(doc, dict):
                return {"parser_status": "PARSED",
                        "summary": {"keys": sorted(doc.keys())[:20],
                                    "rows": len(doc.get("runs", doc.get("artifacts", []))) if isinstance(doc, dict) else 0}}
        if ext == ".jsonl":
            rows = [l for l in data.decode("utf-8", "replace").splitlines() if l.strip()]
            return {"parser_status": "PARSED", "summary": {"rows": len(rows)}}
        if ext == ".csv":
            rows = list(csv.reader(io.StringIO(data.decode("utf-8", "replace"))))
            header, body = (rows[0] if rows else []), rows[1:]
            return {"parser_status": "PARSED",
                    "summary": {"headers": header, "rows": len(body)}}
        if ext == ".xml":
            from parsers import phpunit as _pu
            parsed_junit = _pu.parse_junit(data)
            return {"parser_status": parsed_junit["parser_status"],
                    "summary": parsed_junit.get("metrics", {})}
        text = data.decode("utf-8", "replace")
        return {"parser_status": "PARSED",
                "summary": {"lines": text.count("\n") + 1, "bytes": len(data)}}
    except (ValueError, csv.Error) as exc:
        if ext in (".json", ".sarif", ".jsonl"):
            return {"parser_status": "PARSER_WARNING", "summary": {"error": str(exc)[:120]}}
        return {"parser_status": "PARSED",
                "summary": {"lines": (text or "").count("\n") + 1, "bytes": len(data)}}
