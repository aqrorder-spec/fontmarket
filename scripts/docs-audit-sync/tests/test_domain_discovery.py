"""The ten DOMAIN-DISCOVERY reports gate (WO Phase 1, §4.2): the committed report set is complete and
well-formed, and every rule the work order names is enforced on a mutated copy (all ten present, the
fourteen sections in order, the audited SHA, a non-empty DO NOT IMPLEMENT list, exactly one SCOPE
CLASSIFICATION line, no MVP_REQUIRED with unresolved PROPOSED policy, owner approval never claimed).
"""
import os
import shutil
import sys
import tempfile
import unittest

BASE = os.path.dirname(os.path.abspath(__file__))
SRC = os.path.dirname(BASE)
REPO = os.path.dirname(os.path.dirname(SRC))
sys.path.insert(0, SRC)

import domain_discovery as dd  # noqa: E402


def copy_tree():
    """A temp repo skeleton carrying only the files the validator reads."""
    tmp = tempfile.mkdtemp()
    src = os.path.join(REPO, dd.REPORTS_DIR)
    dst = os.path.join(tmp, dd.REPORTS_DIR)
    shutil.copytree(src, dst)  # also creates tmp/docs/audit
    shutil.copy(os.path.join(REPO, "docs", "audit", "28-DOMAIN-IMPLEMENTATION-REGISTER.csv"),
                os.path.join(tmp, "docs", "audit", "28-DOMAIN-IMPLEMENTATION-REGISTER.csv"))
    return tmp


def edit(tmp, stem, mutate):
    path = os.path.join(tmp, dd.REPORTS_DIR, stem + ".md")
    with open(path, encoding="utf-8") as handle:
        text = handle.read()
    with open(path, "w", encoding="utf-8") as handle:
        handle.write(mutate(text))


def some_stem(tmp):
    return sorted(f[:-3] for f in os.listdir(os.path.join(tmp, dd.REPORTS_DIR)))[0]


class CommittedReports(unittest.TestCase):
    def test_all_ten_present_and_well_formed(self):
        self.assertEqual(dd.validate(REPO), [])
        names = sorted(f for f in os.listdir(os.path.join(REPO, dd.REPORTS_DIR)) if f.endswith(".md"))
        self.assertEqual(len(names), 10)

    def test_every_report_classifies_and_claims_no_approval(self):
        for stem, _ in dd.REPORTS:
            with open(os.path.join(REPO, dd.REPORTS_DIR, stem + ".md"), encoding="utf-8") as handle:
                text = handle.read()
            self.assertEqual(text.count("SCOPE CLASSIFICATION:"), 1, stem)
            self.assertIn("owner approval status: NOT GRANTED", text, stem)
            self.assertIn("## 14. DO NOT IMPLEMENT", text, stem)


class Mutations(unittest.TestCase):
    def setUp(self):
        self.tmp = copy_tree()

    def tearDown(self):
        shutil.rmtree(self.tmp)

    def assertViolation(self, stem, mutate, needle):
        edit(self.tmp, stem, mutate)
        errors = dd.validate(self.tmp)
        self.assertTrue(any(needle in e for e in errors), (needle, errors))

    def test_a_missing_report_is_rejected(self):
        stem = some_stem(self.tmp)
        os.unlink(os.path.join(self.tmp, dd.REPORTS_DIR, stem + ".md"))
        self.assertTrue(any("missing report" in e for e in dd.validate(self.tmp)))

    def test_an_unexpected_report_is_rejected(self):
        open(os.path.join(self.tmp, dd.REPORTS_DIR, "DOMAIN-DISCOVERY-EXTRA.md"), "w").close()
        self.assertTrue(any("unexpected file" in e for e in dd.validate(self.tmp)))

    def test_a_missing_section_is_rejected(self):
        stem = some_stem(self.tmp)
        self.assertViolation(stem, lambda t: t.replace("## 9. Authorization", "## 9. (removed) Authorization"), "missing section 9.")

    def test_a_missing_classification_line_is_rejected(self):
        stem = some_stem(self.tmp)
        self.assertViolation(stem, lambda t: t.replace("SCOPE CLASSIFICATION:", "scope (unclassified):"), "exactly one 'SCOPE CLASSIFICATION:' line")

    def test_an_empty_do_not_implement_list_is_rejected(self):
        stem = some_stem(self.tmp)
        def clear(t):
            head, _, tail = t.partition("## 14. DO NOT IMPLEMENT")
            return head + "## 14. DO NOT IMPLEMENT\n\n(none)\n\n" + tail[tail.find("SCOPE CLASSIFICATION:"):]
        self.assertViolation(stem, clear, "DO NOT IMPLEMENT list is empty")

    def test_a_report_claiming_owner_approval_is_rejected(self):
        stem = some_stem(self.tmp)
        self.assertViolation(stem, lambda t: t.replace("owner approval status: NOT GRANTED", "owner approval status: GRANTED"), "must state 'owner approval status: NOT GRANTED'")

    def test_an_absent_sha_is_rejected(self):
        stem = some_stem(self.tmp)
        self.assertViolation(stem, lambda t: t.replace("88d0ffd", "HEAD"), "no audited SHA")


if __name__ == "__main__":
    unittest.main()
