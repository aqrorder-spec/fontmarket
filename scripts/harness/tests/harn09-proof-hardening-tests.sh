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

echo "== H11-T06: negative-control outcome classification (deterministic fixtures) =="

FIXDIR="$ROOT/scripts/harness/tests/fixtures/harn09-negative-control"
VJSON="$TMP/h11-verdict.json"

classify_pure() { # fixture-path -> verdict JSON on stdout; rc 0 only for the PASS outcome
  python3 "$MANIFEST" classify "$1" --no-record 2>/dev/null
}
vget() { jget "$VJSON" "$1"; } # python expr over the last written verdict

h11_expected() { # fixture base -> "outcome|primary-reason-code"
  case "$1" in
    expected-gate)               printf 'PASS_BLOCKED_BY_UNHEALTHY_DEPENDENCY|EXPECTED_UNHEALTHY_DEPENDENCY' ;;
    timeout-124)                 printf 'INCONCLUSIVE_TIMEOUT|TIMEOUT' ;;
    daemon-unavailable)          printf 'FAIL_DAEMON_OR_IMAGE_ERROR|DOCKER_DAEMON_UNAVAILABLE' ;;
    image-pull-denied)           printf 'FAIL_DAEMON_OR_IMAGE_ERROR|IMAGE_PULL_DENIED' ;;
    image-not-found)             printf 'FAIL_DAEMON_OR_IMAGE_ERROR|IMAGE_NOT_FOUND' ;;
    container-creation-failure)  printf 'FAIL_DAEMON_OR_IMAGE_ERROR|COMMAND_INVOCATION_FAILURE' ;;
    compose-config-invalid)      printf 'FAIL_UNRELATED_COMPOSE_ERROR|COMPOSE_CONFIG_INVALID' ;;
    initializer-started)         printf 'FAIL_INITIALIZER_STARTED|INITIALIZER_STARTED' ;;
    initializer-marker-only)     printf 'FAIL_INITIALIZER_STARTED|INITIALIZER_MARKER_PRESENT' ;;
    bucket-side-effect)          printf 'FAIL_INITIALIZER_STARTED|BUCKET_SIDE_EFFECT_PRESENT' ;;
    missing-inspect)             printf 'INCONCLUSIVE_MISSING_EVIDENCE|INITIALIZER_STATE_MISSING' ;;
    missing-health)             printf 'INCONCLUSIVE_MISSING_EVIDENCE|MINIO_HEALTH_MISSING' ;;
    bucket-probe-unavailable)   printf 'INCONCLUSIVE_MISSING_EVIDENCE|BUCKET_PROBE_UNAVAILABLE' ;;
    exit-zero)                   printf 'INCONCLUSIVE_MISSING_EVIDENCE|CONTRADICTORY_EVIDENCE' ;;
    signal-137)                  printf 'INCONCLUSIVE_MISSING_EVIDENCE|UNKNOWN_COMPOSE_FAILURE' ;;
    *)                           printf 'UNEXPECTED-FIXTURE|NONE' ;;
  esac
}

# H11-T06-01: the classifier contract — every fixture maps to its exact documented
# outcome; unknown/missing/malformed inputs never PASS (fail-closed); exactly ONE
# fixture in the directory yields rc 0 (the fully evidenced expected gate).
for FX in "$FIXDIR"/*.json; do
  BASE="$(basename "$FX" .json)"
  SPEC="$(h11_expected "$BASE")"
  WANT_OUT="${SPEC%%|*}"
  if classify_pure "$FX" > "$VJSON" 2>/dev/null; then RC0=yes; else RC0=no; fi
  GOT_OUT="$(vget 'd["outcome"]' 2>/dev/null || printf unreadable)"
  WANT_RC0="$([ "$WANT_OUT" = "PASS_BLOCKED_BY_UNHEALTHY_DEPENDENCY" ] && printf yes || printf no)"
  if [ "$GOT_OUT" = "$WANT_OUT" ] && [ "$RC0" = "$WANT_RC0" ]; then
    ok "H11-T06-01: $BASE -> $GOT_OUT (rc0=$RC0)"
  else
    bad "H11-T06-01: $BASE -> '$GOT_OUT' rc0=$RC0 (want '$WANT_OUT' rc0=$WANT_RC0)"
  fi
done

printf '{"case_id": "broken' > "$TMP/h11-broken.json"
classify_pure "$TMP/h11-broken.json" > "$VJSON" 2>/dev/null; RC=$?
assert_rc "H11-T06-01b: malformed JSON fails closed (rc nonzero)" "$RC" "1"
assert_eq "H11-T06-01c: malformed JSON -> INCONCLUSIVE_MISSING_EVIDENCE" "$(vget 'd["outcome"]')" "INCONCLUSIVE_MISSING_EVIDENCE"
assert_eq "H11-T06-01d: malformed JSON -> EVIDENCE_SCHEMA_INVALID" "$(vget '",".join(d["reason_codes"])')" "EVIDENCE_SCHEMA_INVALID"

python3 - "$FIXDIR/expected-gate.json" "$TMP/h11-missing-field.json" <<'PY'
import json, sys
d = json.load(open(sys.argv[1]))
del d["command"]["timed_out"]  # a decision field gone missing
json.dump(d, open(sys.argv[2], "w"), indent=2)
PY
classify_pure "$TMP/h11-missing-field.json" > "$VJSON" 2>/dev/null; RC=$?
assert_rc "H11-T06-01e: a missing decision field fails closed" "$RC" "1"
assert_eq "H11-T06-01f: a missing decision field -> EVIDENCE_SCHEMA_INVALID" "$(vget '",".join(d["reason_codes"])')" "EVIDENCE_SCHEMA_INVALID"

printf '{}' > "$TMP/h11-empty.json"
classify_pure "$TMP/h11-empty.json" > "$VJSON" 2>/dev/null; RC=$?
assert_rc "H11-T06-01g: the empty/unknown input fails closed" "$RC" "1"
assert_eq "H11-T06-01h: the empty/unknown input -> INCONCLUSIVE (unknown never defaults to PASS)" "$(vget 'd["outcome"]')" "INCONCLUSIVE_MISSING_EVIDENCE"

# H11-T06-02: timeout regression — a timeout exit (124) with otherwise fully clean
# gate evidence classifies INCONCLUSIVE_TIMEOUT (the timeout outranks the gate).
classify_pure "$FIXDIR/timeout-124.json" > "$VJSON" 2>/dev/null; RC=$?
assert_rc "H11-T06-02a: the timeout fixture is inconclusive (rc nonzero)" "$RC" "1"
assert_eq "H11-T06-02b: 124/timed_out -> INCONCLUSIVE_TIMEOUT" "$(vget 'd["outcome"]')" "INCONCLUSIVE_TIMEOUT"
assert_eq "H11-T06-02c: the reason code is TIMEOUT" "$(vget '",".join(d["reason_codes"])')" "TIMEOUT"
python3 - "$FIXDIR/timeout-124.json" "$TMP/h11-timeout-as-gate.json" <<'PY'
import json, sys
d = json.load(open(sys.argv[1]))
d["command"]["exit_code"] = 1
d["command"]["timed_out"] = False
d["diagnostics"]["compose_error_class"] = "dependency-gate"
json.dump(d, open(sys.argv[2], "w"), indent=2)
PY
classify_pure "$TMP/h11-timeout-as-gate.json" > "$VJSON" 2>/dev/null; RC=$?
assert_rc "H11-T06-02d: the same evidence without the timeout classifies as the gate (rc 0)" "$RC" "0"
assert_eq "H11-T06-02e: the ONLY difference is the timeout — the differential proof" "$(vget 'd["outcome"]')" "PASS_BLOCKED_BY_UNHEALTHY_DEPENDENCY"

# H11-T06-03: daemon unavailable (with the runtime evidence absent — precedence).
classify_pure "$FIXDIR/daemon-unavailable.json" > "$VJSON" 2>/dev/null; RC=$?
assert_rc "H11-T06-03a: daemon-unavailable fails closed" "$RC" "1"
assert_eq "H11-T06-03b: daemon-unavailable -> FAIL_DAEMON_OR_IMAGE_ERROR" "$(vget 'd["outcome"]')" "FAIL_DAEMON_OR_IMAGE_ERROR"
assert_eq "H11-T06-03c: DOCKER_DAEMON_UNAVAILABLE outranks the missing runtime evidence" "$(vget '",".join(d["reason_codes"])')" "DOCKER_DAEMON_UNAVAILABLE"

# H11-T06-04: image/container failure — pull denied, image missing, invocation (125).
classify_pure "$FIXDIR/image-pull-denied.json" > "$VJSON" 2>/dev/null; RC=$?
assert_rc "H11-T06-04a: pull-denied fails closed" "$RC" "1"
assert_eq "H11-T06-04b: pull-denied -> FAIL_DAEMON_OR_IMAGE_ERROR" "$(vget 'd["outcome"]')" "FAIL_DAEMON_OR_IMAGE_ERROR"
assert_eq "H11-T06-04c: pull-denied reason" "$(vget '",".join(d["reason_codes"])')" "IMAGE_PULL_DENIED"
classify_pure "$FIXDIR/image-not-found.json" > "$VJSON" 2>/dev/null; RC=$?
assert_rc "H11-T06-04d: image-not-found fails closed" "$RC" "1"
assert_eq "H11-T06-04e: image-not-found -> FAIL_DAEMON_OR_IMAGE_ERROR" "$(vget 'd["outcome"]')" "FAIL_DAEMON_OR_IMAGE_ERROR"
assert_eq "H11-T06-04f: image-not-found reason" "$(vget '",".join(d["reason_codes"])')" "IMAGE_NOT_FOUND"
classify_pure "$FIXDIR/container-creation-failure.json" > "$VJSON" 2>/dev/null; RC=$?
assert_rc "H11-T06-04g: the 125 invocation failure fails closed" "$RC" "1"
assert_eq "H11-T06-04h: exit 125 -> FAIL_DAEMON_OR_IMAGE_ERROR" "$(vget 'd["outcome"]')" "FAIL_DAEMON_OR_IMAGE_ERROR"
assert_eq "H11-T06-04i: COMMAND_INVOCATION_FAILURE reason (never a gate PASS)" "$(vget '",".join(d["reason_codes"])')" "COMMAND_INVOCATION_FAILURE"

# H11-T06-05: invalid Compose config (no runtime lane evidence needed).
classify_pure "$FIXDIR/compose-config-invalid.json" > "$VJSON" 2>/dev/null; RC=$?
assert_rc "H11-T06-05a: config-invalid fails closed" "$RC" "1"
assert_eq "H11-T06-05b: config-invalid -> FAIL_UNRELATED_COMPOSE_ERROR" "$(vget 'd["outcome"]')" "FAIL_UNRELATED_COMPOSE_ERROR"
assert_eq "H11-T06-05c: COMPOSE_CONFIG_INVALID outranks the absent runtime evidence" "$(vget '",".join(d["reason_codes"])')" "COMPOSE_CONFIG_INVALID"

# H11-T06-06: the initializer starts then exits while minio is unhealthy.
classify_pure "$FIXDIR/initializer-started.json" > "$VJSON" 2>/dev/null; RC=$?
assert_rc "H11-T06-06a: initializer-started fails closed" "$RC" "1"
assert_eq "H11-T06-06b: initializer started -> FAIL_INITIALIZER_STARTED" "$(vget 'd["outcome"]')" "FAIL_INITIALIZER_STARTED"
assert_eq "H11-T06-06c: the reason code is INITIALIZER_STARTED" "$(vget '",".join(d["reason_codes"])')" "INITIALIZER_STARTED"

# H11-T06-07: the expected dependency gate — the ONLY fixture that classifies PASS.
classify_pure "$FIXDIR/expected-gate.json" > "$VJSON" 2>/dev/null; RC=$?
assert_rc "H11-T06-07a: the fully evidenced gate classifies PASS (rc 0)" "$RC" "0"
assert_eq "H11-T06-07b: the gate outcome" "$(vget 'd["outcome"]')" "PASS_BLOCKED_BY_UNHEALTHY_DEPENDENCY"
assert_eq "H11-T06-07c: the gate reason code" "$(vget '",".join(d["reason_codes"])')" "EXPECTED_UNHEALTHY_DEPENDENCY"
assert_eq "H11-T06-07d: the gate maps to matrix PASS" "$(vget 'd["matrix_status"]')" "PASS"
RC0_COUNT=0
for FX in "$FIXDIR"/*.json; do
  if classify_pure "$FX" >/dev/null 2>&1; then RC0_COUNT=$((RC0_COUNT+1)); fi
done
assert_eq "H11-T06-07e: EXACTLY one fixture in the directory yields rc 0 (the gate)" "$RC0_COUNT" "1"

# H11-T06-08: missing/contradictory evidence — INCONCLUSIVE unless execution is
# positively proven (the marker conflict is the exception).
classify_pure "$FIXDIR/missing-inspect.json" > "$VJSON" 2>/dev/null; RC=$?
assert_rc "H11-T06-08a: missing inspect fails closed" "$RC" "1"
assert_eq "H11-T06-08b: missing inspect -> INCONCLUSIVE_MISSING_EVIDENCE" "$(vget 'd["outcome"]')" "INCONCLUSIVE_MISSING_EVIDENCE"
assert_eq "H11-T06-08c: INITIALIZER_STATE_MISSING reason" "$(vget '",".join(d["reason_codes"])')" "INITIALIZER_STATE_MISSING"
classify_pure "$FIXDIR/missing-health.json" > "$VJSON" 2>/dev/null; RC=$?
assert_eq "H11-T06-08d: missing minio health -> INCONCLUSIVE_MISSING_EVIDENCE" "$(vget 'd["outcome"]')" "INCONCLUSIVE_MISSING_EVIDENCE"
assert_eq "H11-T06-08e: MINIO_HEALTH_MISSING reason" "$(vget '",".join(d["reason_codes"])')" "MINIO_HEALTH_MISSING"
classify_pure "$FIXDIR/bucket-probe-unavailable.json" > "$VJSON" 2>/dev/null; RC=$?
assert_eq "H11-T06-08f: bucket probe unavailable -> INCONCLUSIVE_MISSING_EVIDENCE" "$(vget 'd["outcome"]')" "INCONCLUSIVE_MISSING_EVIDENCE"
assert_eq "H11-T06-08g: BUCKET_PROBE_UNAVAILABLE reason" "$(vget '",".join(d["reason_codes"])')" "BUCKET_PROBE_UNAVAILABLE"
classify_pure "$FIXDIR/exit-zero.json" > "$VJSON" 2>/dev/null; RC=$?
assert_eq "H11-T06-08h: exit 0 with clean state -> INCONCLUSIVE (0 never sufficient for PASS)" "$(vget 'd["outcome"]')" "INCONCLUSIVE_MISSING_EVIDENCE"
assert_eq "H11-T06-08i: CONTRADICTORY_EVIDENCE reason" "$(vget '",".join(d["reason_codes"])')" "CONTRADICTORY_EVIDENCE"
classify_pure "$FIXDIR/signal-137.json" > "$VJSON" 2>/dev/null; RC=$?
assert_eq "H11-T06-08j: signal 137 -> INCONCLUSIVE (never infer blocking from a signal)" "$(vget 'd["outcome"]')" "INCONCLUSIVE_MISSING_EVIDENCE"
assert_eq "H11-T06-08k: UNKNOWN_COMPOSE_FAILURE reason" "$(vget '",".join(d["reason_codes"])')" "UNKNOWN_COMPOSE_FAILURE"
classify_pure "$FIXDIR/initializer-marker-only.json" > "$VJSON" 2>/dev/null; RC=$?
assert_eq "H11-T06-08l: the marker conflict is execution-positively-proven -> FAIL_INITIALIZER_STARTED" "$(vget 'd["outcome"]')" "FAIL_INITIALIZER_STARTED"
assert_eq "H11-T06-08m: INITIALIZER_MARKER_PRESENT reason" "$(vget '",".join(d["reason_codes"])')" "INITIALIZER_MARKER_PRESENT"
classify_pure "$FIXDIR/bucket-side-effect.json" > "$VJSON" 2>/dev/null; RC=$?
assert_eq "H11-T06-08n: the bucket side effect is execution-positively-proven -> FAIL_INITIALIZER_STARTED" "$(vget 'd["outcome"]')" "FAIL_INITIALIZER_STARTED"

# H11-T06-09: manifest integration — every classification persists through the
# current manifest API; PASS/FAIL/BLOCKED/NOT_RUN stay distinct; gate stays OPEN.
MD7="$TMP/evd7"
python3 "$MANIFEST" --dir "$MD7" init --commit deadbeef --run-id 48 >/dev/null 2>&1
python3 "$MANIFEST" --dir "$MD7" classify "$FIXDIR/expected-gate.json" >/dev/null 2>&1; RC=$?
assert_rc "H11-T06-09a: the PASS classification persists (rc 0)" "$RC" "0"
assert_eq "H11-T06-09b: H09-T10 recorded PASS through the manifest API" "$(jget "$MD7/manifest.json" 'd["runtime"]["tests"]["H09-T10"]')" "PASS"
assert_eq "H11-T06-09c: the manifest carries the negative_control verdict block" "$(jget "$MD7/manifest.json" 'd["negative_control"]["outcome"]')" "PASS_BLOCKED_BY_UNHEALTHY_DEPENDENCY"
if [ -f "$MD7/negative-control-classification.json" ]; then ok "H11-T06-09d: the classification record file exists"; else bad "H11-T06-09d: the classification record file is missing"; fi
valid_json "H11-T06-09e: the classification record is valid JSON" "$MD7/negative-control-classification.json"
python3 "$MANIFEST" --dir "$MD7" classify "$FIXDIR/timeout-124.json" >/dev/null 2>&1; RC=$?
assert_rc "H11-T06-09f: the inconclusive classification fails closed (rc nonzero)" "$RC" "1"
assert_eq "H11-T06-09g: the inconclusive classification records FAIL (never a pass)" "$(jget "$MD7/manifest.json" 'd["runtime"]["tests"]["H09-T10"]')" "FAIL"
assert_grep "H11-T06-09h: the classified reason is machine-recorded" 'classified INCONCLUSIVE_TIMEOUT' "$MD7/manifest.json"
python3 "$MANIFEST" --dir "$MD7" set-test H09-T01 PASS >/dev/null 2>&1
python3 "$MANIFEST" --dir "$MD7" finalize >/dev/null 2>&1
assert_eq "H11-T06-09i: the release gate stays OPEN" "$(jget "$MD7/manifest.json" 'd["release_gate"]["status"]')" "OPEN"
SUMNC="$(python3 "$MANIFEST" --dir "$MD7" summary 2>/dev/null || true)"
assert_grep "H11-T06-09j: the summary reports the classification (inconclusive never a pass)" 'Negative control \(H09-T10\) classification: INCONCLUSIVE_TIMEOUT' <<<"$SUMNC"
MD8="$TMP/evd8"
python3 "$MANIFEST" --dir "$MD8" init --commit deadbeef --run-id 49 >/dev/null 2>&1
python3 "$MANIFEST" --dir "$MD8" set-registry denied >/dev/null 2>&1
python3 "$MANIFEST" --dir "$MD8" skip-matrix --reason REGISTRY_ACCESS_DENIED >/dev/null 2>&1
assert_eq "H11-T06-09k: the registry-denied BLOCKED vocabulary stays distinct from a classified FAIL" "$(jget "$MD8/manifest.json" 'd["runtime"]["tests"]["H09-T10"]+"|"+d["runtime"]["test_reasons"]["H09-T10"]')" "BLOCKED|REGISTRY_ACCESS_DENIED"
assert_eq "H11-T06-09l: no classification block exists on the never-executed path" "$(jget "$MD8/manifest.json" '"negative_control" in d')" "False"

# H11-T06-10: shell integration — rc preservation, output capture, quoting, stdin,
# and the live-lane wiring invariants (cleanup/signal/timeout wiring is guarded by
# the R1-T08/R2-T05 lanes above, which must stay green unchanged).
PASS_RC=0; classify_pure "$FIXDIR/expected-gate.json" >/dev/null 2>&1 || PASS_RC=$?
assert_rc "H11-T06-10a: rc 0 ONLY for the PASS outcome" "$PASS_RC" "0"
NONPASS_RC=0; classify_pure "$FIXDIR/exit-zero.json" >/dev/null 2>&1 || NONPASS_RC=$?
assert_rc "H11-T06-10b: rc nonzero for every non-PASS outcome" "$NONPASS_RC" "1"
ALLVALID=1
for FX in "$FIXDIR"/*.json; do
  classify_pure "$FX" > "$TMP/h11-v.json" 2>/dev/null || true
  python3 -m json.tool "$TMP/h11-v.json" >/dev/null 2>&1 || ALLVALID=0
done
assert_eq "H11-T06-10c: every fixture yields a parseable verdict JSON" "$ALLVALID" "1"
mkdir -p "$TMP/h11 dir with spaces"
cp "$FIXDIR/expected-gate.json" "$TMP/h11 dir with spaces/ev.json"
if classify_pure "$TMP/h11 dir with spaces/ev.json" > "$VJSON" 2>/dev/null; then
  assert_eq "H11-T06-10d: quoted paths with spaces classify correctly" "$(vget 'd["outcome"]')" "PASS_BLOCKED_BY_UNHEALTHY_DEPENDENCY"
else
  bad "H11-T06-10d: the spaced-path classification invocation failed"
fi
if python3 "$MANIFEST" classify - --no-record < "$FIXDIR/expected-gate.json" > "$VJSON" 2>/dev/null; then
  assert_eq "H11-T06-10e: stdin evidence (-) classifies" "$(vget 'd["outcome"]')" "PASS_BLOCKED_BY_UNHEALTHY_DEPENDENCY"
else
  bad "H11-T06-10e: the stdin classification invocation failed"
fi
assert_grep "H11-T06-10f: the live negative-control lane routes the verdict through the classifier" 'mrun classify --evidence-file' "$SCRIPT"
assert_nogrep "H11-T06-10g: the exit-code assertion is gone (a nonzero rc is never the verdict)" 'NEG_RC.{0,8}-ne 0' "$SCRIPT"
assert_grep "H11-T06-10h: the negative compose output is captured for diagnostics" 'negative-control-compose\.log' "$SCRIPT"
assert_grep "H11-T06-10i: the evidence + classification records are persisted" 'negative-control-(evidence|classification)\.json' "$SCRIPT"
assert_grep "H11-T06-10j: the runner timeout implementation is recorded (never assumed GNU-specific)" 'timeout --version' "$SCRIPT"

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
