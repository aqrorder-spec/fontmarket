"""DOCS-SYNC-02/-03 unit lanes: docs-only path classification and code-evidence SHA walk.

Covers AT-008/009/010 (allowlist semantics), AT-014 (fail-closed family) and
AT-044 (audit_head vs code_evidence separation) at the pure-function level.
"""
import os
import subprocess
import sys
import tempfile
import unittest
import shutil

BASE = os.path.dirname(os.path.abspath(__file__))
SRC = os.path.dirname(BASE)
sys.path.insert(0, SRC)

import git_diff  # noqa: E402


def git(args, cwd):
    return subprocess.run(["git"] + args, cwd=cwd, check=True,
                          capture_output=True, text=True).stdout


def commit_all(cwd, msg):
    git(["add", "-A"], cwd)
    git(["commit", "-q", "-m", msg, "--allow-empty"], cwd)
    return git(["rev-parse", "HEAD"], cwd).strip()


def write(cwd, relpath, content):
    path = os.path.join(cwd, relpath)
    os.makedirs(os.path.dirname(path), exist_ok=True)
    with open(path, "w", encoding="utf-8") as f:
        f.write(content)


class DocsOnlyClassifier(unittest.TestCase):
    def test_allowlist_paths_are_docs_only(self):
        for p in ("docs/audit/README.md", "docs/PROGRESS.md", "docs/deep/nested/x.md",
                  "README.md", ".github/audit/workflow-registry.json"):
            self.assertTrue(git_diff.path_is_docs_only(p), p)

    def test_any_other_path_is_code(self):
        for p in ("app/X.php", "modules/Identity/Controllers/A.php",
                  "scripts/harness/run.sh", "composer.json", "composer.lock",
                  "phpunit.xml", "package.json", "vite.config.ts", "spark",
                  ".github/workflows/ci.yml", "deploy/local-harness/docker-compose.yml",
                  "unknown_random.bin", "tests/FooTest.php"):
            self.assertFalse(git_diff.path_is_docs_only(p), p)

    def test_docs_root_itself_is_not_matched(self):
        # "docs" bare never appears in a name-only diff; the rule requires a child
        self.assertFalse(git_diff.path_is_docs_only("docs"))

    def test_glob_semantics_match_bash_case(self):
        # bash case pattern docs/* matches nested paths; so must the python matcher
        self.assertTrue(git_diff.path_matches("docs/a/b/c.md", "docs/*"))
        self.assertTrue(git_diff.path_matches("README.md", "README.md"))
        self.assertFalse(git_diff.path_matches("docs2/x.md", "docs/*"))
        # ** must match at any depth including none for **/* semantics
        self.assertTrue(git_diff.path_matches("README.md", "**/*"))
        self.assertTrue(git_diff.path_matches("deep/a/b/c.php", "**/*"))
        self.assertTrue(git_diff.path_matches("a.php", "**/*"))


class CodeEvidenceWalk(unittest.TestCase):
    def setUp(self):
        self.cwd = tempfile.mkdtemp(prefix="das-docsonly-")
        git(["init", "-q", "-b", "main"], self.cwd)
        git(["config", "user.email", "t@example.invalid"], self.cwd)
        git(["config", "user.name", "t"], self.cwd)

    def tearDown(self):
        shutil.rmtree(self.cwd, ignore_errors=True)

    def test_docs_only_head_resolves_to_ancestor_code_commit(self):
        write(self.cwd, "app/X.php", "<?php\n")
        write(self.cwd, "docs/a.md", "a\n")
        a = commit_all(self.cwd, "A: code")
        write(self.cwd, "docs/notes.md", "n\n")
        write(self.cwd, "README.md", "readme\n")
        b = commit_all(self.cwd, "B: docs-only")
        write(self.cwd, ".github/audit/module-registry.json", "{}\n")
        c = commit_all(self.cwd, "C: audit registry only")
        self.assertEqual(git_diff.code_evidence_sha(b, cwd=self.cwd), a)
        self.assertEqual(git_diff.code_evidence_sha(c, cwd=self.cwd), a)
        self.assertNotEqual(b, a)

    def test_code_head_is_its_own_code_evidence(self):
        write(self.cwd, "app/Y.php", "<?php\n")
        d = commit_all(self.cwd, "D: code")
        self.assertEqual(git_diff.code_evidence_sha(d, cwd=self.cwd), d)

    def test_unknown_path_is_code_fail_closed(self):
        write(self.cwd, "zzz-unknown.bin", "\0\0")
        e = commit_all(self.cwd, "E: unknown path")
        self.assertEqual(git_diff.code_evidence_sha(e, cwd=self.cwd), e)

    def test_root_and_merge_commits_fail_closed_to_code(self):
        write(self.cwd, "app/root.php", "<?php\n")
        root = commit_all(self.cwd, "root")
        self.assertEqual(git_diff.code_evidence_sha(root, cwd=self.cwd), root)
        git(["checkout", "-q", "-b", "side"], self.cwd)
        write(self.cwd, "docs/side.md", "s\n")
        commit_all(self.cwd, "side docs")
        git(["checkout", "-q", "main"], self.cwd)
        write(self.cwd, "docs/main2.md", "m\n")
        commit_all(self.cwd, "main docs")
        git(["merge", "-q", "--no-ff", "-m", "merge", "side"], self.cwd)
        merge = git(["rev-parse", "HEAD"], self.cwd).strip()
        self.assertEqual(git_diff.code_evidence_sha(merge, cwd=self.cwd), merge)

    def test_commit_changed_paths_first_parent(self):
        write(self.cwd, "app/X.php", "<?php\n")
        write(self.cwd, "docs/a.md", "a\n")
        a = commit_all(self.cwd, "A")
        write(self.cwd, "app/Y.php", "<?php\n")
        write(self.cwd, "docs/b.md", "b\n")
        b = commit_all(self.cwd, "B")
        self.assertEqual(set(git_diff.commit_changed_paths(b, cwd=self.cwd)),
                         {"app/Y.php", "docs/b.md"})
        self.assertEqual(set(git_diff.commit_changed_paths(a, cwd=self.cwd)),
                         {"app/X.php", "docs/a.md"})

    def test_diff_paths_between_two_shas(self):
        write(self.cwd, "app/X.php", "<?php\n")
        a = commit_all(self.cwd, "A")
        write(self.cwd, "app/Y.php", "<?php\n")
        write(self.cwd, "docs/c.md", "c\n")
        b = commit_all(self.cwd, "B")
        self.assertEqual(set(git_diff.diff_paths(a, b, cwd=self.cwd)),
                         {"app/Y.php", "docs/c.md"})
        self.assertEqual(git_diff.diff_paths(b, b, cwd=self.cwd), [])


if __name__ == "__main__":
    unittest.main()
