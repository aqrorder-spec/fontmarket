"""DOCS-SYNC-04 artifact ZIP safety lanes (AT-031, AT-033, AT-055):
traversal/absolute/symlink rejection, bomb limits, allowlisted-format parsing,
binary inventoried-only (never executed, never parsed as text).
"""
import io
import json
import os
import sys
import unittest
import zipfile

BASE = os.path.dirname(os.path.abspath(__file__))
SRC = os.path.dirname(BASE)
sys.path.insert(0, SRC)

import artifacts  # noqa: E402

SMALL = {"max_artifact_compressed_bytes": 10 * 1024 * 1024,
         "max_run_expanded_bytes": 1024 * 1024,
         "max_zip_entries": 100,
         "max_text_file_bytes": 200,
         "max_log_bytes_per_run": 1024 * 1024,
         "max_compression_ratio": 100}


def zbytes(entries):
    """entries: list of (name, data, external_attr|None)"""
    buf = io.BytesIO()
    with zipfile.ZipFile(buf, "w", zipfile.ZIP_DEFLATED) as z:
        for name, data, attr in entries:
            info = zipfile.ZipInfo(name)
            if attr is not None:
                info.external_attr = attr
            z.writestr(info, data, compress_type=zipfile.ZIP_DEFLATED)
    return buf.getvalue()


class ZipSafety(unittest.TestCase):
    def test_path_traversal_rejected(self):
        out = artifacts.inspect_zip(zbytes([("../evil.txt", b"x", None)]), SMALL)
        self.assertEqual(out["state"], "ARTIFACT_INVALID")
        self.assertTrue(any("traversal" in w.lower() for w in out["warnings"]))

    def test_absolute_path_rejected(self):
        out = artifacts.inspect_zip(zbytes([("/etc/passwd", b"x", None)]), SMALL)
        self.assertEqual(out["state"], "ARTIFACT_INVALID")

    def test_symlink_entry_rejected(self):
        attr = (0o120777 << 16)  # symlink mode bits
        out = artifacts.inspect_zip(zbytes([("link", b"target", attr)]), SMALL)
        self.assertEqual(out["state"], "ARTIFACT_INVALID")
        self.assertTrue(any("symlink" in w.lower() for w in out["warnings"]))

    def test_compression_bomb_hits_limit(self):
        bomb = b"\0" * (500 * 1024)  # expands 500KB of zeros
        out = artifacts.inspect_zip(zbytes([("bomb.bin", bomb, None)]), SMALL)
        self.assertEqual(out["state"], "ARTIFACT_LIMIT_EXCEEDED")
        self.assertTrue(any("ratio" in w.lower() for w in out["warnings"]), out["warnings"])

    def test_excessive_entry_count_hits_limit(self):
        entries = [("f%d.txt" % i, b"x", None) for i in range(150)]
        out = artifacts.inspect_zip(zbytes(entries), SMALL)
        self.assertEqual(out["state"], "ARTIFACT_LIMIT_EXCEEDED")

    def test_valid_zip_is_ok_with_entry_digests(self):
        data = zbytes([("evidence.json", json.dumps({"a": 1}).encode(), None),
                       ("notes.md", b"# hi\n", None)])
        out = artifacts.inspect_zip(data, SMALL)
        self.assertEqual(out["state"], "OK")
        self.assertEqual(len(out["entries"]), 2)
        for e in out["entries"]:
            self.assertEqual(len(e["sha256"]), 64)

    def test_php_and_binary_entries_are_inventoried_not_parsed(self):
        data = zbytes([("tool.php", b"<?php echo 1;", None),
                       ("image.png", b"\x89PNG", None)])
        out = artifacts.inspect_zip(data, SMALL)
        self.assertEqual(out["state"], "OK")
        statuses = {e["name"]: e["parser_status"] for e in out["entries"]}
        self.assertEqual(statuses["tool.php"], "UNSUPPORTED_FORMAT")
        self.assertEqual(statuses["image.png"], "UNSUPPORTED_FORMAT")


class EntryParsing(unittest.TestCase):
    def test_json_entry_parsed_with_summary(self):
        out = artifacts.parse_entry("m.json", json.dumps({"k": [1, 2]}).encode(), SMALL)
        self.assertEqual(out["parser_status"], "PARSED")
        self.assertTrue("rows" in out["summary"] or "keys" in out["summary"])

    def test_csv_entry_row_count(self):
        out = artifacts.parse_entry("m.csv", b"a,b\n1,2\n3,4\n", SMALL)
        self.assertEqual(out["parser_status"], "PARSED")
        self.assertEqual(out["summary"]["rows"], 2)

    def test_jsonl_entry_row_count(self):
        out = artifacts.parse_entry("m.jsonl", b'{"a":1}\n{"a":2}\n', SMALL)
        self.assertEqual(out["parser_status"], "PARSED")
        self.assertEqual(out["summary"]["rows"], 2)

    def test_junit_xml_parsed(self):
        xml = (b'<?xml version="1.0"?><testsuites tests="10" assertions="40" failures="1" errors="0" skipped="2">'
               b'<testsuite name="T" tests="10" assertions="40" failures="1" errors="0" skipped="2"/></testsuites>')
        out = artifacts.parse_entry("junit.xml", xml, SMALL)
        self.assertEqual(out["parser_status"], "PARSED")
        self.assertEqual(out["summary"]["tests"], 10)
        self.assertEqual(out["summary"]["failures"], 1)
        self.assertEqual(out["summary"]["skipped"], 2)

    def test_oversize_text_entry_hits_limit_not_parsed(self):
        out = artifacts.parse_entry("big.log", b"x" * 300, SMALL)
        self.assertEqual(out["parser_status"], "LIMIT_EXCEEDED")

    def test_malformed_json_is_parser_warning_never_pass(self):
        out = artifacts.parse_entry("bad.json", b"{not json", SMALL)
        self.assertEqual(out["parser_status"], "PARSER_WARNING")

    def test_empty_text_entry_is_missing_evidence(self):
        out = artifacts.parse_entry("empty.log", b"", SMALL)
        self.assertEqual(out["parser_status"], "MISSING_EVIDENCE")


if __name__ == "__main__":
    unittest.main()
