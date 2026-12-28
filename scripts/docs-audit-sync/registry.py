"""Registry loading and validation for the three DOCS-AUDIT-SYNC registries
(work order §7/§8/§9): workflow registry (incl. path-rule drift vs live YAML),
module registry (28 domains, root freshness) and the documentation map
(dynamic coverage with UNMAPPED_AUDIT_DOCUMENT fallback).
"""
import json
import os
import re

import git_diff

REGISTRY_DIR = ".github/audit"
COVERAGE_ROOTS = ("docs/audit", "docs/plans", "docs/runbooks",
                  "docs/external", "docs/history")


class RegistryError(Exception):
    pass


def load_registries(repo_root="."):
    out = {}
    for name in ("workflow-registry.json", "module-registry.json",
                 "documentation-map.json"):
        path = os.path.join(repo_root, REGISTRY_DIR, name)
        if not os.path.isfile(path):
            raise RegistryError("missing registry: %s" % path)
        with open(path, encoding="utf-8") as f:
            out[name.split("-")[0] if name.startswith("workflow") else
                ("module" if name.startswith("module") else "documentation_map")] = json.load(f)
    return {"workflow": out["workflow"], "module": out["module"],
            "documentation_map": out["documentation_map"]}


def list_tracked_all(repo_root="."):
    """The §9.4 coverage universe: tracked files under the five coverage roots."""
    return git_diff.list_tracked(list(COVERAGE_ROOTS), cwd=repo_root)


def list_all_tracked(repo_root="."):
    """Every tracked file in the repository — the universe for validating the
    documentation map's explicit document targets (README.md and the canonical
    ledgers live outside the coverage roots)."""
    return git_diff.git(["ls-files"], cwd=repo_root).split()


# ---------------------------------------------------------------- YAML drift
def extract_workflow_yaml_meta(path):
    """Minimal, conservative extractor for `name:`, `on.push.paths` and the
    presence of `workflow_dispatch`. Anything unexpected records a parse
    warning instead of a guess."""
    meta = {"name": None, "push_paths": None, "workflow_dispatch": False,
             "parse_warning": None}
    try:
        with open(path, encoding="utf-8") as f:
            lines = f.readlines()
    except OSError as exc:
        meta["parse_warning"] = "unreadable: %s" % exc
        return meta
    if any("on: {" in l or "on: [" in l for l in lines):
        meta["parse_warning"] = "flow-style `on:` mapping not supported"
        return meta
    # top-level name
    for line in lines:
        m = re.match(r"^name:\s*(.+)\s*$", line)
        if m:
            meta["name"] = m.group(1).strip().strip("'\"")
            break
    # locate `on:` block
    on_indent = None
    for idx, line in enumerate(lines):
        if re.match(r"^on:\s*$", line):
            on_indent = _indent(line)
            body = lines[idx + 1:]
            break
    if on_indent is None:
        meta["parse_warning"] = "no `on:` block found"
        return meta
    push_indent = None
    for j, line in enumerate(body):
        if not line.strip():
            continue
        ind = _indent(line)
        if ind <= on_indent:
            break
        m = re.match(r"^(\s*)(push|workflow_dispatch|pull_request|schedule):\s*(.*)$", line)
        if m and m.group(2) == "push":
            push_indent = ind
            push_body = body[j + 1:]
            break
        if m and m.group(2) == "workflow_dispatch":
            meta["workflow_dispatch"] = True
        if ind > on_indent and not m:
            continue
    for line in body:
        m = re.match(r"^(\s*)workflow_dispatch:\s*(.*)$", line)
        if m and _indent(line) == on_indent + 2:
            meta["workflow_dispatch"] = True
    if push_indent is None:
        return meta
    paths = []
    for line in push_body:
        if not line.strip():
            continue
        ind = _indent(line)
        if ind <= push_indent:
            if re.match(r"^\s*(workflow_dispatch|pull_request|schedule):", line) and ind == push_indent:
                m = re.match(r"^\s*workflow_dispatch:", line)
                if m and ind == push_indent:
                    meta["workflow_dispatch"] = True
                break
            if ind <= on_indent:
                break
            continue
        m = re.match(r"^\s*-\s*(.+?)\s*$", line)
        if m and ind > push_indent:
            value = m.group(1).strip()
            if value.startswith("paths:") or value.startswith("branches:"):
                continue
            paths.append(value.strip("'\""))
        elif re.match(r"^\s*(branches|paths|filters):", line):
            continue
        else:
            continue
    if paths:
        meta["push_paths"] = paths
    return meta


def _indent(line):
    return len(line) - len(line.lstrip(" "))


def validate_workflow_registry(wf_registry, repo_root="."):
    findings = []
    for entry in wf_registry.get("workflows", []):
        wf_file = os.path.join(repo_root, entry.get("workflow_file", ""))
        if not os.path.isfile(wf_file):
            findings.append({"type": "WORKFLOW_FILE_MISSING", "workflow": entry.get("id"),
                             "detail": entry.get("workflow_file")})
            continue
        meta = extract_workflow_yaml_meta(wf_file)
        if meta["parse_warning"]:
            findings.append({"type": "WORKFLOW_YAML_UNPARSEABLE", "workflow": entry.get("id"),
                             "detail": meta["parse_warning"]})
            continue
        if meta["name"] != entry.get("workflow_name"):
            findings.append({"type": "WORKFLOW_NAME_DRIFT", "workflow": entry.get("id"),
                             "detail": "registry=%r yaml=%r" % (entry.get("workflow_name"), meta["name"])})
        if entry.get("consumer"):
            continue  # consumers have no push trigger; path rules are empty by design
        rules = sorted(entry.get("path_rules", []))
        yaml_paths = meta["push_paths"]
        if yaml_paths is None:
            if rules != ["**/*"]:
                findings.append({"type": "WORKFLOW_PATH_RULE_DRIFT", "workflow": entry.get("id"),
                                 "detail": "yaml has no push paths (all paths) but registry=%r" % rules})
        elif sorted(yaml_paths) != rules:
            findings.append({"type": "WORKFLOW_PATH_RULE_DRIFT", "workflow": entry.get("id"),
                             "detail": "yaml=%r registry=%r" % (sorted(yaml_paths), rules)})
    return findings


# ---------------------------------------------------------------- module registry
def validate_module_registry(module_registry, repo_root="."):
    findings = []
    modules_dir = os.path.join(repo_root, "modules")
    for m in module_registry.get("modules", []):
        for root in m.get("roots", []):
            if not os.path.isdir(os.path.join(repo_root, root)):
                findings.append({"type": "ROOT_MISSING_ON_DISK", "module": m.get("id"),
                                 "detail": root})
        if not m.get("roots"):
            # a rootless claim must not collide with a real module directory whose
            # name matches the canonical domain's leading word
            candidates = [m.get("name", "")]
            for sep in (" / ", " & "):
                candidates.append(m.get("name", "").split(sep)[0].strip())
            for cand in candidates:
                if cand and os.path.isdir(os.path.join(modules_dir, cand)):
                    findings.append({"type": "ROOTLESS_BUT_ROOT_EXISTS", "module": m.get("id"),
                                     "detail": "modules/%s exists while the row claims NO MODULE ROOT FOUND" % cand})
                    break
    return findings


# ---------------------------------------------------------------- documentation map
def _match_rule(path, documentation_map):
    docs = documentation_map.get("documents", [])
    hits = [d for d in docs if d.get("path") == path]
    if hits:
        return hits[0].get("classification"), "explicit"
    for rule in documentation_map.get("glob_rules", []):
        if git_diff.path_matches(path, rule.get("pattern", "")):
            return rule.get("classification"), "glob:%s" % rule.get("pattern")
    return None, None


def classify_document(path, documentation_map):
    cls, _ = _match_rule(path, documentation_map)
    return cls


def coverage(tracked_files, documentation_map):
    docs = documentation_map.get("documents", [])
    seen = {}
    duplicates = []
    for d in docs:
        p = d.get("path")
        if p in seen:
            duplicates.append(p)
        seen[p] = d.get("classification")
    classifications = {}
    unmapped = []
    for path in tracked_files:
        cls, _ = _match_rule(path, documentation_map)
        if cls is None:
            unmapped.append(path)
        else:
            classifications[path] = cls
    return {"classifications": classifications, "unmapped": sorted(unmapped),
            "duplicate_explicit": sorted(set(duplicates))}


def validate_document_targets(documentation_map, tracked_files):
    findings = []
    tracked = set(tracked_files)
    for d in documentation_map.get("documents", []):
        p = d.get("path")
        if p and p not in tracked:
            findings.append({"type": "MISSING_DOCUMENT_TARGET", "path": p})
    return findings


# ---------------------------------------------------------------- applicability
def classify_run(run, wf_registry):
    name = run.get("name")
    for entry in wf_registry.get("workflows", []):
        if entry.get("workflow_name") == name:
            role = "consumer" if entry.get("consumer") else "source"
            return {"mapped": True, "workflow_id": entry.get("id"), "role": role,
                    "name": name}
    return {"mapped": False, "workflow_id": None, "role": "unknown", "name": name}


def applicable_workflows(changed_paths, wf_registry):
    """Source workflows whose path rules match any changed path (the push that
    created the code-evidence commit decides which workflows were expected)."""
    out = []
    for entry in wf_registry.get("workflows", []):
        if entry.get("consumer"):
            continue
        rules = entry.get("path_rules", [])
        if any(git_diff.path_matches(p, r) for p in changed_paths for r in rules):
            out.append(entry.get("id"))
    return out
