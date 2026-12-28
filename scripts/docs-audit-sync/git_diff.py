"""Git-side helpers: docs-only classification, code-evidence SHA resolution and
changed-path discovery (work order §4.1/§6.1). Pure git plumbing — no network,
no checkout mutation, fail-closed on anything ambiguous.
"""
import re
import subprocess

# The Phase-1 documentation-only allowlist — the exact complement of the
# ci.yml `detect-changes` job's bash `case` allowlist (work order §6.1):
# `docs/*|README.md|.github/audit/*` (bash case `*` crosses directories).
DOCS_ONLY_RULES = ("docs/**", "README.md", ".github/audit/**")


class GitDiffError(Exception):
    pass


def path_matches(path, pattern):
    """Bash-case-style glob match: `*` and `**` cross directory separators,
    `**/` may also match zero directories. Keeps the detector allowlist and
    the workflow path rules on identical semantics."""
    regex = ""
    i = 0
    while i < len(pattern):
        if pattern[i] == "*":
            if pattern.startswith("**/", i):
                regex += "(?:.*/)?"
                i += 3
                continue
            if pattern.startswith("**", i):
                regex += ".*"
                i += 2
                continue
            regex += ".*"
            i += 1
            continue
        if pattern[i] == "?":
            regex += "."
            i += 1
            continue
        regex += re.escape(pattern[i])
        i += 1
    return re.fullmatch(regex, path) is not None


def path_is_docs_only(path):
    return any(path_matches(path, rule) for rule in DOCS_ONLY_RULES)


def git(args, cwd):
    proc = subprocess.run(["git"] + args, cwd=cwd, capture_output=True, text=True)
    if proc.returncode != 0:
        raise GitDiffError("git %s failed: %s" % (" ".join(args), proc.stderr.strip()))
    return proc.stdout


def commit_parent_count(sha, cwd="."):
    out = git(["rev-list", "--parents", "-n", "1", sha], cwd=cwd).split()
    return len(out) - 1


def commit_changed_paths(sha, cwd="."):
    """First-parent diff paths for a commit (the push that carried it).
    `--root` makes the root commit list its full tree (fail-closed: a commit
    with no diff paths would otherwise look documentation-only)."""
    out = git(["diff-tree", "--no-commit-id", "--name-only", "-r", "--root", sha], cwd=cwd)
    return [p for p in out.splitlines() if p]


def code_evidence_sha(audit_head, cwd="."):
    """Walk the first-parent chain from audit_head backwards; the newest commit
    whose first-parent diff contains a non-documentation path (or which is a
    merge/root/empty-diff commit — fail-closed) is the code-evidence SHA."""
    shas = git(["rev-list", "--first-parent", audit_head], cwd=cwd).split()
    for sha in shas:
        if commit_parent_count(sha, cwd=cwd) != 1:
            return sha  # merge or root: treat as code-carrying, never infer docs-only
        paths = commit_changed_paths(sha, cwd=cwd)
        if not paths:
            return sha  # root commit (diff-tree empty without --root): fail closed
        if any(not path_is_docs_only(p) for p in paths):
            return sha
    raise GitDiffError("no code-carrying ancestor found for %s" % audit_head)


def diff_paths(from_sha, to_sha, cwd="."):
    if from_sha == to_sha:
        return []
    out = git(["diff", "--name-only", from_sha, to_sha], cwd=cwd)
    return [p for p in out.splitlines() if p]


def list_tracked(patterns, cwd="."):
    """`git ls-files` for explicit pathspecs (directories or globs)."""
    out = git(["ls-files", "--"] + list(patterns), cwd=cwd)
    return [p for p in out.splitlines() if p]
