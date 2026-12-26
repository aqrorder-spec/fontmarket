#!/usr/bin/env bash
# HARN-09 proof-harness hardening tests — RF-01..RF-03 (the 2026-12-26 work
# order's test-first lanes). Runnable standalone (bash 5.x + python3; PyYAML,
# ShellCheck and Docker used only when present — absent toolchains are recorded
# as SKIP, never claimed) and wired as an always-on step of the HARN-09
# workflow so CI enforces them on every run.
#
# Usage: bash scripts/harness/tests/harn09-proof-hardening-tests.sh
# shellcheck disable=SC1090  # the sourced path is computed at runtime
set -u

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.." && pwd)"
SCRIPT="$ROOT/scripts/harness/harn09-compose-proof.sh"
MANIFEST="$ROOT/scripts/harness/harn09-manifest.py"
WF="$ROOT/.github/workflows/harness-harn09.yml"
COMPOSE_FILE="$ROOT/deploy/local-harness/docker-compose.yml"

PASSED=0; FAILED=0; SKIPPED=0
ok()    { PASSED=$((PASSED+1)); printf '  [ok]    %s\n' "$1"; }
bad()   { FAILED=$((FAILED+1)); printf '  [FAIL]  %s\n' "$1"; }
skipd() { SKIPPED=$((SKIPPED+1)); printf '  [skip]  %s\n' "$1"; }

assert_eq() { # desc got want
  if [ "$2" = "$3" ]; then ok "$1"; else bad "$1 (got '$2' want '$3')"; fi
}
assert_rc() { # desc rc want
  if [ "$2" -eq "$3" ]; then ok "$1"; else bad "$1 (rc=$2 want=$3)"; fi
}
assert_grep() { # desc pattern [file] — file omitted => stdin (herestring)
  local input="${3:-/dev/stdin}"
  if grep -qE -- "$2" "$input" 2>/dev/null; then ok "$1"; else bad "$1 (pattern '$2' not found)"; fi
}
assert_nogrep() { # desc pattern [file] — file omitted => stdin (herestring)
  local input="${3:-/dev/stdin}"
  if grep -qE -- "$2" "$input" 2>/dev/null; then bad "$1 (forbidden pattern '$2' present)"; else ok "$1"; fi
}
valid_json() { # desc file
  if python3 -m json.tool "$2" >/dev/null 2>&1; then ok "$1"; else bad "$1 ($(basename "$2") is not valid JSON)"; fi
}
jget() { # file python-expr-over-d  -> prints value
  python3 - "$1" "$2" <<'PY'
import json, sys
d = json.load(open(sys.argv[1]))
print(eval(sys.argv[2], {"d": d}))
PY
}

# callf <function> [args...] — run a pure function from the proof script in a
# subshell (HARN09_SOURCE_ONLY=1 keeps the source side-effect free once the
# hardening lands; against the baseline the source aborts and the call fails,
# which is exactly the red-phase signal).
callf() (
  # shellcheck disable=SC2034
  # shellcheck disable=SC1090
  HARN09_SOURCE_ONLY=1
  . "$SCRIPT" >/dev/null 2>&1 || true
  "$@"
)

TMP="$(mktemp -d)"; trap 'rm -rf "$TMP"' EXIT

HAVE_YAML=0; python3 -c 'import yaml' >/dev/null 2>&1 && HAVE_YAML=1
HAVE_DOCKER=0; command -v docker >/dev/null 2>&1 && HAVE_DOCKER=1
HAVE_SHELLCHECK=0; command -v shellcheck >/dev/null 2>&1 && HAVE_SHELLCHECK=1

echo "== RF-01: run-scoped container names / generated Compose override =="

S1="$(callf harn09_sanitize_run_key 'run/123 abc#XYZ')"
assert_eq "R1-T01a: unsupported run-ID characters are stripped" "$S1" "run123abcXYZ"
S2="$(callf harn09_sanitize_run_key '0123456789012345678901234567890')"
assert_eq "R1-T01b: run key bounded to 24 chars" "${#S2}" "24"
S3="$(callf harn09_run_key '')"
assert_eq "R1-T01c: empty run key falls back to 'local'" "$S3" "local"

P="$(callf harn09_project_for k1)"; N="$(callf harn09_neg_project_for "$P")"
CM="$(callf harn09_container_for "$P" minio)"; CI="$(callf harn09_container_for "$P" createbuckets)"
NM="$(callf harn09_container_for "$N" minio)"; NI="$(callf harn09_container_for "$N" createbuckets)"
assert_eq "R1-T02a: normal and negative project names are distinct" "$([ "$P" != "$N" ] && echo yes || echo no)" "yes"
if callf harn09_name_ok "$CM" && callf harn09_name_ok "$CI" && callf harn09_name_ok "$NM" && callf harn09_name_ok "$NI"; then
  ok "R1-T02b: all four container names satisfy the Docker name constraints (charset, length <= 63)"
else
  bad "R1-T02b: a generated container name violates the Docker constraints ($CM/$CI/$NM/$NI)"
fi
if [ "$(printf '%s\n%s\n%s\n%s\n' "$CM" "$CI" "$NM" "$NI" | sort -u | wc -l)" = "4" ]; then
  ok "R1-T02c: the four container names are pairwise unique"
else
  bad "R1-T02c: container-name collision inside one run"
fi

P2="$(callf harn09_project_for k2)"; N2="$(callf harn09_neg_project_for "$P2")"
ALL8="$(printf '%s\n%s\n%s\n%s\n%s\n%s\n%s\n%s\n' \
  "$CM" "$CI" "$NM" "$NI" \
  "$(callf harn09_container_for "$P2" minio)" "$(callf harn09_container_for "$P2" createbuckets)" \
  "$(callf harn09_container_for "$N2" minio)" "$(callf harn09_container_for "$N2" createbuckets)" | sort)"
if [ "$(printf '%s\n' "$ALL8" | uniq -d | wc -l)" = "0" ]; then
  ok "R1-T03: two independent run IDs share zero container names (normal + negative)"
else
  bad "R1-T03: two independent runs share a container name: $(printf '%s\n' "$ALL8" | uniq -d | tr '\n' ' ')"
fi

OV="$TMP/override.normal.yml"
callf harn09_emit_override "$CM" "$CI" normal > "$OV"
if [ "$HAVE_YAML" = "1" ] && python3 - "$OV" "$CM" "$CI" <<'PY'
import sys, yaml
d = yaml.safe_load(open(sys.argv[1]))
assert d["services"]["minio"]["container_name"] == sys.argv[2], d
assert d["services"]["createbuckets"]["container_name"] == sys.argv[3], d
assert "healthcheck" not in d["services"]["minio"], "normal override must not touch the healthcheck"
PY
then ok "R1-T04a: normal override YAML carries the run-scoped names (and only the names)"; else bad "R1-T04a: normal override invalid (parse/structure)"; fi
assert_nogrep "R1-T04b: normal override references no fixed global container name" 'fontmarket-(minio|clamav|mailpit)' "$OV"

NEGOV="$TMP/override.negative.yml"
callf harn09_emit_override "$NM" "$NI" negative > "$NEGOV"
if [ "$HAVE_YAML" = "1" ] && python3 - "$NEGOV" "$NM" "$NI" <<'PY'
import sys, yaml
d = yaml.safe_load(open(sys.argv[1]))
assert d["services"]["minio"]["container_name"] == sys.argv[2], d
assert d["services"]["createbuckets"]["container_name"] == sys.argv[3], d
hc = d["services"]["minio"]["healthcheck"]
assert hc["test"] == ["CMD", "false"], hc
assert hc["interval"] == "2s" and hc["timeout"] == "1s", hc
assert hc["retries"] == 3 and hc["start_period"] == "1s", hc
PY
then ok "R1-T05a: negative override keeps the exact failing-healthcheck posture with negative-scoped names"; else bad "R1-T05a: negative override invalid (parse/structure/posture)"; fi
assert_nogrep "R1-T05b: negative override references no fixed global container name" 'fontmarket-(minio|clamav|mailpit)' "$NEGOV"

DC_COUNT="$(grep -c 'docker compose' "$SCRIPT" 2>/dev/null || true)"
assert_eq "R1-T06a: every docker compose call routes through exactly the two project wrappers" "${DC_COUNT:-0}" "2"
assert_grep "R1-T06b: the normal wrapper carries the project + base + run-scoped override" 'dc\(\).*-p.*-f.*-f' "$SCRIPT"
assert_grep "R1-T06c: the negative wrapper carries the project + base + negative override" 'dcneg\(\).*-p.*-f.*-f' "$SCRIPT"
assert_nogrep "R1-T07a: no docker CLI target uses any fixed global container name" 'docker (inspect|restart|rm|stop|logs|exec|start|kill) +fontmarket-' "$SCRIPT"
assert_nogrep "R1-T07b: nothing ever targets the developer default harness project" 'fontmarket-local-harness' "$SCRIPT"
assert_grep "R1-T08a: cleanup is wired to EXIT" 'trap cleanup EXIT' "$SCRIPT"
assert_grep "R1-T08b: INT/TERM/HUP are routed through exit so cleanup fires on signals" 'trap .*exit.*(INT|TERM|HUP)' "$SCRIPT"

echo "== RF-02: dependency-gating proof logic (state + timing evidence) =="

LINE="$(callf harn09_observation_line '2026-12-27T00:00:01Z' "$P" minio "$CM" running starting '' '' poll observed)"
echo "$LINE" > "$TMP/obs1.jsonl"
if [ -n "$LINE" ] && python3 - "$TMP/obs1.jsonl" <<'PY'
import json, sys, re
rec = json.loads(open(sys.argv[1]).read().strip())
need = ["ts","project","service","container","state","health","started_at","exit_code","assertion","result"]
assert set(rec.keys()) >= set(need), sorted(rec.keys())
assert re.match(r"^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$", rec["ts"]), rec["ts"]
PY
then ok "R2-T01: an observation line is valid JSON with the required fields (UTC ISO-8601 ts)"; else bad "R2-T01: observation line missing/invalid"; fi

callf harn09_dep_invariant_ok running starting;  RC=$?
assert_rc "R2-T02a: initializer observed running while minio starting => violation" "$RC" "1"
callf harn09_dep_invariant_ok exited unhealthy;   RC=$?
assert_rc "R2-T02b: initializer exited while minio unhealthy => violation" "$RC" "1"
callf harn09_dep_invariant_ok created starting;   RC=$?
assert_rc "R2-T02c: initializer created while minio starting => no violation" "$RC" "0"
callf harn09_dep_invariant_ok running healthy;    RC=$?
assert_rc "R2-T02d: initializer running with minio healthy => no violation" "$RC" "0"

callf harn09_withheld_ok created '0001-01-01T00:00:00Z'; RC=$?
assert_rc "R2-T03a: created + zero StartedAt => withheld (never started)" "$RC" "0"
callf harn09_withheld_ok created '';                 RC=$?
assert_rc "R2-T03b: created + empty StartedAt => withheld" "$RC" "0"
callf harn09_withheld_ok running '2026-12-27T00:00:05Z'; RC=$?
assert_rc "R2-T03c: running with a real StartedAt => NOT withheld (fail-closed)" "$RC" "1"
callf harn09_withheld_ok exited  '2026-12-27T00:00:05Z'; RC=$?
assert_rc "R2-T03d: exited with a real StartedAt => NOT withheld" "$RC" "1"

{
  callf harn09_observation_line '2026-12-27T00:00:01Z' "$P" minio "$CM" running starting '' '' poll observed
  callf harn09_observation_line '2026-12-27T00:00:03Z' "$P" createbuckets "$CI" created unknown '' '' poll observed
  callf harn09_observation_line '2026-12-27T00:00:05Z' "$P" minio "$CM" running healthy '' '' DEP-A2 ok
} > "$TMP/good.jsonl"
callf harn09_validate_jsonl "$TMP/good.jsonl" >/dev/null 2>&1; RC=$?
assert_rc "R2-T04a: the JSONL validator accepts a clean observation file" "$RC" "0"
printf '{"ts": "broken",\n' >> "$TMP/good.jsonl"
callf harn09_validate_jsonl "$TMP/good.jsonl" >/dev/null 2>&1; RC=$?
assert_rc "R2-T04b: the JSONL validator rejects a corrupted observation file" "$RC" "1"

assert_grep "R2-T05a: the negative-control compose up is bounded by timeout (via the exec helper)" 'timeout [0-9]+ +bash' "$SCRIPT"
assert_grep "R2-T05a2: the exec helper is generated for the bounded wait" 'neg-up\.sh' "$SCRIPT"
DLC="$(grep -c 'deadline=' "$SCRIPT" 2>/dev/null || true)"
if [ "${DLC:-0}" -ge 3 ]; then ok "R2-T05b: the polling loops are deadline-bounded ($DLC deadline loops)"; else bad "R2-T05b: polling loops are not deadline-bounded (found ${DLC:-0})"; fi
callf harn09_ts_ge '2026-12-27T00:00:05Z' '2026-12-27T00:00:01Z'; RC=$?
assert_rc "R2-T06a: StartedAt >= healthy transition (ordered) accepted" "$RC" "0"
callf harn09_ts_ge '2026-12-27T00:00:01Z' '2026-12-27T00:00:05Z'; RC=$?
assert_rc "R2-T06b: StartedAt < healthy transition (mis-ordered) rejected" "$RC" "1"

echo "== RF-03: manifest + evidence pack (machine-readable, fail-closed) =="

MD="$TMP/evd"
runm() { python3 "$MANIFEST" --dir "$MD" "$@"; }

if runm init --commit deadbeefcafe --run-id 42 >/dev/null 2>&1; then
  ok "R3-T01a: manifest init creates the evidence dir + manifest.json"
else
  bad "R3-T01a: manifest init failed (module missing or broken)"
fi
valid_json "R3-T01b: manifest.json is valid JSON" "$MD/manifest.json"
assert_eq "R3-T01c: schema_version is 1" "$(jget "$MD/manifest.json" 'd["schema_version"]')" "1"
assert_eq "R3-T01d: repository recorded" "$(jget "$MD/manifest.json" 'd["repository"]')" "aqrorder-spec/fontmarket"
assert_eq "R3-T01e: commit recorded" "$(jget "$MD/manifest.json" 'd["commit"]')" "deadbeefcafe"
assert_eq "R3-T01f: all nine H09 test IDs initialized NOT_RUN" "$(jget "$MD/manifest.json" 'len(d["runtime"]["tests"])==9 and all(v=="NOT_RUN" for v in d["runtime"]["tests"].values())')" "True"
assert_eq "R3-T01g: the expected evidence files are listed (as absent before creation)" "$(jget "$MD/manifest.json" 'len(d["files"])>=13 and all(v=="absent" for v in d["files"].values())')" "True"

runm set-static PASS >/dev/null 2>&1; RC=$?
assert_rc "R3-T02a: static outcome recordable" "$RC" "0"
runm set-registry denied >/dev/null 2>&1; RC=$?
assert_rc "R3-T02b: registry denial recordable" "$RC" "0"
runm skip-matrix --reason REGISTRY_ACCESS_DENIED >/dev/null 2>&1; RC=$?
assert_rc "R3-T02c: skip-matrix records the blocked state" "$RC" "0"
assert_eq "R3-T02d: every runtime test is BLOCKED (registry denied — never PASS)" "$(jget "$MD/manifest.json" 'all(v=="BLOCKED" for v in d["runtime"]["tests"].values())')" "True"
assert_eq "R3-T02e: the blocked reason is explicit per test" "$(jget "$MD/manifest.json" 'd["runtime"]["test_reasons"]["H09-T01"]')" "REGISTRY_ACCESS_DENIED"
assert_eq "R3-T02f: runtime status/reason_code BLOCKED" "$(jget "$MD/manifest.json" 'd["runtime"]["status"]+"|"+str(d["runtime"]["reason_code"])')" "BLOCKED|REGISTRY_ACCESS_DENIED"
assert_eq "R3-T02g: disposition STATIC_ONLY_RUNTIME_BLOCKED (never VERIFIED)" "$(jget "$MD/manifest.json" 'd["disposition"]')" "STATIC_ONLY_RUNTIME_BLOCKED"
if [ -f "$MD/runtime-status.json" ]; then ok "R3-T02h: runtime-status.json written on the skipped path"; else bad "R3-T02h: runtime-status.json missing on the skipped path"; fi
valid_json "R3-T02i: runtime-status.json is valid JSON" "$MD/runtime-status.json"
if [ -f "$MD/live-proof.log" ]; then ok "R3-T02j: live-proof.log placeholder written on the skipped path"; else bad "R3-T02j: live-proof.log missing on the skipped path"; fi
assert_grep "R3-T02k: the placeholder says NOT executed (never a pass)" 'NOT (be )?execut' "$MD/live-proof.log"

assert_eq "R3-T03a: the skip path never produces a PASS" "$(jget "$MD/manifest.json" 'any(v=="PASS" for v in d["runtime"]["tests"].values())')" "False"
if grep -q '"VERIFIED"' "$MD/manifest.json" 2>/dev/null; then bad "R3-T03b: the skip path claims VERIFIED"; else ok "R3-T03b: the skip path never claims VERIFIED"; fi
MD2="$TMP/evd2"
python3 "$MANIFEST" --dir "$MD2" init --commit deadbeef --run-id 43 >/dev/null 2>&1
python3 "$MANIFEST" --dir "$MD2" set-runtime EXECUTED >/dev/null 2>&1
python3 "$MANIFEST" --dir "$MD2" skip-matrix --reason REGISTRY_ACCESS_DENIED >/dev/null 2>&1
assert_eq "R3-T03c: skip-matrix cannot clobber an already-executed runtime status" "$(jget "$MD2/manifest.json" 'd["runtime"]["status"]')" "EXECUTED"

MD3="$TMP/evd3"
python3 "$MANIFEST" --dir "$MD3" init --commit deadbeef --run-id 44 >/dev/null 2>&1
python3 "$MANIFEST" --dir "$MD3" set-test H09-T01 PASS >/dev/null 2>&1
python3 "$MANIFEST" --dir "$MD3" set-test H09-T02 FAIL --reason 'assertion failed' >/dev/null 2>&1
python3 "$MANIFEST" --dir "$MD3" abort H09-T02 >/dev/null 2>&1
python3 "$MANIFEST" --dir "$MD3" finalize >/dev/null 2>&1
assert_eq "R3-T04a: an executed-and-failed assertion maps runtime FAILED" "$(jget "$MD3/manifest.json" 'd["runtime"]["status"]')" "FAILED"
assert_eq "R3-T04b: disposition RUNTIME_FAILED" "$(jget "$MD3/manifest.json" 'd["disposition"]')" "RUNTIME_FAILED"
assert_eq "R3-T04c: unreached tests are NOT_RUN with the abort reason" "$(jget "$MD3/manifest.json" 'd["runtime"]["tests"]["H09-T03"]+"|"+d["runtime"]["test_reasons"].get("H09-T03","")')" "NOT_RUN|not reached - matrix aborted at H09-T02"
valid_json "R3-T04d: manifest stays valid JSON through the failure path" "$MD3/manifest.json"

MD4="$TMP/evd4"
python3 "$MANIFEST" --dir "$MD4" init --commit deadbeef --run-id 45 >/dev/null 2>&1
python3 "$MANIFEST" --dir "$MD4" set-registry granted-credentials >/dev/null 2>&1
for T in $(callf harn09_tests_list); do python3 "$MANIFEST" --dir "$MD4" set-test "$T" PASS >/dev/null 2>&1; done
python3 "$MANIFEST" --dir "$MD4" set-runtime EXECUTED >/dev/null 2>&1
python3 "$MANIFEST" --dir "$MD4" set-cleanup OK >/dev/null 2>&1
python3 "$MANIFEST" --dir "$MD4" finalize >/dev/null 2>&1
assert_eq "R3-T05a: all-pass + granted => RUNTIME_MATRIX_EXECUTED" "$(jget "$MD4/manifest.json" 'd["disposition"]')" "RUNTIME_MATRIX_EXECUTED"
assert_eq "R3-T05b: VERIFIED is never claimed by the CI lane (owner drill evidence rule)" "$(jget "$MD4/manifest.json" 'd["disposition"]=="VERIFIED"')" "False"
assert_eq "R3-T05c: the release gate stays OPEN with the owner-side note" "$(jget "$MD4/manifest.json" 'd["release_gate"]["status"]')" "OPEN"

MD5="$TMP/evd5"
python3 "$MANIFEST" --dir "$MD5" init --commit deadbeef --run-id 46 >/dev/null 2>&1
printf 'live proof placeholder\n' > "$MD5/live-proof.log"
python3 "$MANIFEST" --dir "$MD5" finalize >/dev/null 2>&1
assert_eq "R3-T06a: present files are recorded present" "$(jget "$MD5/manifest.json" 'd["files"]["manifest.json"]+"/"+d["files"]["live-proof.log"]')" "present/present"
assert_eq "R3-T06b: missing files are explicitly absent (never silently omitted)" "$(jget "$MD5/manifest.json" 'd["files"]["compose-rendered.json"]+"/"+d["files"]["cleanup.log"]')" "absent/absent"
assert_eq "R3-T06c: checksums exist only for present files" "$(jget "$MD5/manifest.json" '("live-proof.log" in d["checksums"]) and ("compose-rendered.json" not in d["checksums"])')" "True"

SUMDEN="$(python3 "$MANIFEST" --dir "$MD" summary 2>/dev/null || true)"
assert_grep "R3-T07a: denied summary reports static PASS separately" 'Static compose contract: PASS' <<<"$SUMDEN"
assert_grep "R3-T07b: denied summary reports the registry denial" 'Registry access: DENIED' <<<"$SUMDEN"
assert_grep "R3-T07c: denied summary carries the corrected BLOCKED wording" 'BLOCKED . REGISTRY ACCESS' <<<"$SUMDEN"
assert_grep "R3-T07d: denied summary separates CI job from the release gate" 'This is NOT a CI-job failure' <<<"$SUMDEN"
assert_grep "R3-T07e: denied summary keeps the release gate OPEN" 'release gate (remains|stays) OPEN' <<<"$SUMDEN"
if grep -qi 'not release-blocking' <<<"$SUMDEN" 2>/dev/null; then bad "R3-T07f: the retired 'not release-blocking' wording still in the summary"; else ok "R3-T07f: the retired 'not release-blocking' wording is gone from the summary"; fi
SUMEXE="$(python3 "$MANIFEST" --dir "$MD4" summary 2>/dev/null || true)"
assert_grep "R3-T07g: executed summary reports EXECUTED with per-case pointer" 'Runtime proof matrix: EXECUTED' <<<"$SUMEXE"

MD6="$TMP/evd6"
python3 "$MANIFEST" --dir "$MD6" init --commit deadbeef --run-id 47 >/dev/null 2>&1
VALIDALL=1
for CMDLINE in "set-static PASS" "set-registry denied" "skip-matrix --reason REGISTRY_ACCESS_DENIED" "set-cleanup NOT_RUN" "finalize"; do
  # shellcheck disable=SC2086  # intentional word-splitting of the subcommand line
  python3 "$MANIFEST" --dir "$MD6" $CMDLINE >/dev/null 2>&1 || VALIDALL=0
  python3 -m json.tool "$MD6/manifest.json" >/dev/null 2>&1 || VALIDALL=0
done
assert_eq "R3-T08: manifest stays valid JSON across every mutation path" "$VALIDALL" "1"

for F in "$SCRIPT" "$MANIFEST" "$WF"; do
  if [ -f "$F" ] && grep -qi 'not release-blocking' "$F" 2>/dev/null; then bad "R3-T09: retired wording still present in $(basename "$F")"; else ok "R3-T09: retired wording absent from $(basename "$F")"; fi
done
assert_grep "R3-T09b: the corrected sentence present in the workflow deny notice" 'CI evidence lane completed' "$WF"
assert_grep "R3-T09c: the corrected sentence present in the summary renderer" 'This is NOT a CI-job failure' "$MANIFEST"

assert_grep "R3-T10a: upload errors on a missing evidence directory" 'if-no-files-found: error' "$WF"
assert_grep "R3-T10b: the whole evidence directory is uploaded (not a brittle file list)" 'path: *build/harn09-evidence' "$WF"
MATRIX_IF="$(grep -c "if: env.REGISTRY_ACCESS == 'granted-anonymous' || env.REGISTRY_ACCESS == 'granted-credentials'" "$WF" 2>/dev/null || true)"
assert_eq "R3-T10c: the live matrix stays gated on registry access" "${MATRIX_IF:-0}" "1"
ALW="$(grep -c 'if: always()' "$WF" 2>/dev/null || true)"
if [ "${ALW:-0}" -ge 3 ]; then ok "R3-T10d: recorder/summary/upload steps are always-on ($ALW)"; else bad "R3-T10d: expected >=3 always-on steps, found ${ALW:-0}"; fi
INIT_LINE="$(grep -n 'harn09-compose-proof.sh init' "$WF" 2>/dev/null | head -1 | cut -d: -f1)"
RENDER_LINE="$(grep -n 'config --format json' "$WF" 2>/dev/null | head -1 | cut -d: -f1)"
if [ -n "${INIT_LINE:-}" ] && [ -n "${RENDER_LINE:-}" ] && [ "$INIT_LINE" -lt "$RENDER_LINE" ]; then
  ok "R3-T10e: the manifest is initialized before the static assertions run (init@$INIT_LINE render@$RENDER_LINE)"
else
  bad "R3-T10e: manifest init must precede the render+assertions (init@${INIT_LINE:-none} render@${RENDER_LINE:-none})"
fi
assert_grep "R3-T10f: the hardening tests run as an always-on workflow step" 'harn09-proof-hardening-tests.sh' "$WF"

echo "== Toolchain gates (honest — absent toolchains recorded, never claimed) =="

bash -n "$SCRIPT" 2>/dev/null; RC1=$?
bash -n "$0" 2>/dev/null; RC2=$?
if [ "$RC1" -eq 0 ] && [ "$RC2" -eq 0 ]; then ok "G-T01: bash -n passes on the proof script and this suite"; else bad "G-T01: bash -n syntax failure (script rc=$RC1 suite rc=$RC2)"; fi
if python3 -m py_compile "$MANIFEST" >/dev/null 2>&1; then ok "G-T02: the manifest module compiles"; else bad "G-T02: manifest module missing/does not compile"; fi

if [ "$HAVE_SHELLCHECK" = "1" ]; then
  if shellcheck -s bash "$SCRIPT" "$0" >/dev/null 2>&1; then ok "G-T03: ShellCheck passes on both shell files"; else bad "G-T03: ShellCheck findings (see above)"; fi
else
  skipd "G-T03: ShellCheck not installed here — recorded as SKIP, not claimed"
fi

if [ "$HAVE_YAML" = "1" ]; then
  if python3 -c 'import yaml,sys; yaml.safe_load(open(sys.argv[1]))' "$WF" >/dev/null 2>&1; then
    ok "G-T04: the workflow YAML parses"
  else
    bad "G-T04: the workflow YAML does not parse"
  fi
else
  skipd "G-T04: PyYAML not installed here — recorded as SKIP"
fi

if [ "$HAVE_DOCKER" = "1" ] && [ -f "$OV" ] && [ -f "$NEGOV" ]; then
  D1=0; docker compose -f "$COMPOSE_FILE" -f "$OV" config --quiet >/dev/null 2>&1 || D1=$?
  D2=0; docker compose -f "$COMPOSE_FILE" -f "$NEGOV" config --quiet >/dev/null 2>&1 || D2=$?
  if [ "$D1" -eq 0 ] && [ "$D2" -eq 0 ]; then ok "G-T05: base+normal and base+negative merged Compose contracts validate"; else bad "G-T05: merged Compose contract invalid (normal rc=$D1 negative rc=$D2)"; fi
else
  skipd "G-T05: Docker runtime unavailable here — recorded BLOCKED, never simulated"
fi

echo
echo "HARN-09 hardening suite: $PASSED passed / $FAILED failed / $SKIPPED skipped (toolchain-gated)"
[ "$FAILED" -eq 0 ] || exit 1
exit 0
