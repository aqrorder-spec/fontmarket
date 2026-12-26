#!/usr/bin/env bash
# HARN-09 live proof matrix — RF-01..RF-03 hardened (the 2026-12-26 work order).
# Executes ONLY when the exact pinned MinIO images are pullable on this runner
# (see .github/workflows/harness-harn09.yml, the gate that invokes this script).
#
# Proof matrix (test IDs and semantics unchanged; the PROOF HARNESS hardened):
#   H09-T01  the exact pinned images are pulled; identity/digests recorded
#   H09-T02  `mc` is an executable INSIDE the server image (PATH lookup)
#   H09-T03  the built-in `local` alias resolves on a fresh MC config
#   H09-T04  the exact healthcheck command's last probe exits 0 (health log)
#   H09-T05  minio transitions to healthy inside a bounded window
#   H09-T06  createbuckets is withheld until service_healthy, then exits 0
#   H09-T07  the harness bucket exists + the anonymous access policy is none
#   H09-T08  a restart with the persistent volume keeps bucket + health
#   H09-T10  negative control: an unhealthy minio keeps the initializer
#            withheld (state + StartedAt + no-marker + no-bucket evidence)
#
# Hardening (RF-01..03, 2026-12-26):
#   RF-01  run-scoped container names via a generated per-run Compose override
#          (mktemp dir); every Compose operation carries the project name plus
#          base plus override; no fixed global container name is ever
#          inspected/restarted/removed; the developer's default harness
#          project is never touched; cleanup runs on success, failure,
#          signal and early exit and never masks the primary exit code.
#   RF-02  the dependency gate is PROVEN: ONE concurrent `up` of both
#          services with timestamped observations (dependency-observations
#          .jsonl), the withheld-until-healthy invariant, Docker's own
#          StartedAt vs healthy-transition ordering, and a negative control
#          asserting the initializer never started while minio was unhealthy.
#          Recorded limitation: the temporal evidence is poll + Docker
#          inspect StartedAt/health-log timestamps — no docker-events stream
#          is captured, so no stronger claim is made than the data proves.
#   RF-03  every status mutation goes through scripts/harness/harn09-manifest
#          .py (manifest.json is the machine-readable record; runtime-status
#          .json and the live-proof record always exist; BLOCKED / SKIPPED /
#          NOT_RUN are explicit and never a pass).
#
# Pure functions above the HARN09_SOURCE_ONLY guard are unit-tested by
# scripts/harness/tests/harn09-proof-hardening-tests.sh (source the script
# with HARN09_SOURCE_ONLY=1 to use them).

COMPOSE_FILE="deploy/local-harness/docker-compose.yml"
MINIO_IMAGE="quay.io/minio/minio:RELEASE.2025-10-15T17-29-55Z"
MC_IMAGE="quay.io/minio/mc:RELEASE.2025-08-13T08-35-41Z"
EVIDENCE_DIR="${HARN09_EVIDENCE_DIR:-build/harn09-evidence}"

# ---- pure functions (safe to source; no side effects) -----------------------

harn09_sanitize_run_key() { # strip unsupported chars; bound to 24
  printf '%s' "$1" | tr -cd 'a-zA-Z0-9_-' | cut -c1-24
}
harn09_run_key() { # sanitized key with the 'local' fallback
  local key
  key="$(harn09_sanitize_run_key "$1")"
  printf '%s' "${key:-local}"
}
harn09_project_for()     { printf 'fontmarket-harn09-%s' "$1"; }
harn09_neg_project_for() { printf '%s-neg' "$1"; }
harn09_container_for()   { printf '%s-%s' "$1" "$2"; }
harn09_name_ok() { # Docker name constraints: leading alnum, charset, <= 63
  [[ "$1" =~ ^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,62}$ ]]
}
harn09_utc_now() { date -u +%Y-%m-%dT%H:%M:%SZ; }
harn09_tests_list() {
  printf 'H09-T01 H09-T02 H09-T03 H09-T04 H09-T05 H09-T06 H09-T07 H09-T08 H09-T10'
}
harn09_emit_override() { # $1 minio container  $2 createbuckets container  $3 mode
  if [ "$3" = "negative" ]; then
    printf 'services:\n  minio:\n    container_name: "%s"\n    healthcheck:\n      test: ["CMD", "false"]\n      interval: 2s\n      timeout: 1s\n      retries: 3\n      start_period: 1s\n  createbuckets:\n    container_name: "%s"\n' "$1" "$2"
  else
    printf 'services:\n  minio:\n    container_name: "%s"\n  createbuckets:\n    container_name: "%s"\n' "$1" "$2"
  fi
}
harn09_observation_line() { # ts project service container state health started_at exit_code assertion result
  printf '{"ts":"%s","project":"%s","service":"%s","container":"%s","state":"%s","health":"%s","started_at":"%s","exit_code":"%s","assertion":"%s","result":"%s"}\n' \
    "$1" "$2" "$3" "$4" "$5" "$6" "$7" "$8" "$9" "${10}"
}
harn09_dep_invariant_ok() { # $1 initializer state  $2 minio health -> 0 ok, 1 violation
  case "$1" in
    running|exited|dead) [ "$2" = "healthy" ] || return 1 ;;
  esac
  return 0
}
harn09_withheld_ok() { # $1 initializer state  $2 StartedAt -> 0 withheld, 1 started
  [ "$1" = "created" ] || return 1
  case "$2" in
    ""|0001-01-01T00:00:00Z) return 0 ;;
  esac
  return 1
}
harn09_ts_ge() { # $1 >= $2 (same-format ISO-8601 UTC strings)
  [[ "$1" > "$2" || "$1" = "$2" ]]
}
harn09_ts_trunc() { # truncate an RFC3339Nano timestamp to second granularity
  printf '%s' "$1" | cut -c1-19
}
harn09_validate_jsonl() { # $1 file — every line must be a JSON object with the required keys
  python3 - "$1" <<'PY'
import json, sys
need = {"ts", "project", "service", "container", "state", "health",
        "started_at", "exit_code", "assertion", "result"}
ok = True
with open(sys.argv[1], "r", encoding="utf-8") as f:
    for line in f:
        line = line.strip()
        if not line:
            continue
        try:
            rec = json.loads(line)
        except Exception:
            ok = False
            break
        if not (isinstance(rec, dict) and need <= set(rec.keys())):
            ok = False
            break
        if not isinstance(rec["ts"], str) or len(rec["ts"]) != 20:
            ok = False
            break
sys.exit(0 if ok else 1)
PY
}

if [ "${HARN09_SOURCE_ONLY:-0}" = "1" ]; then
  # unit-test sourcing mode: pure functions only, no execution
# shellcheck disable=SC2317  # return works when sourced; exit 0 covers direct execution
  return 0 2>/dev/null || exit 0
fi

set -Eeuo pipefail

# ---- shared helpers ---------------------------------------------------------

HARN09_HOME="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
mrun() { python3 "$HARN09_HOME/harn09-manifest.py" --dir "$EVIDENCE_DIR" "$@"; }
log()  { printf '[harn09] %s\n' "$*"; }

CURRENT_TEST="H09-T00"
fail() { # records the failing test in the manifest, then exits 1
  printf '[harn09][FAIL] %s\n' "$*" >&2
  mrun set-test "$CURRENT_TEST" FAIL \
    --reason "matrix failure at $CURRENT_TEST (see the live-proof record)" \
    >/dev/null 2>&1 || true
  mrun abort "$CURRENT_TEST" >/dev/null 2>&1 || true
  exit 1
}

wait_health() { # $1 run-scoped container  $2 expected status  $3 seconds
  local container="$1" want="$2" limit="$3" status=""
  local deadline=$((SECONDS + limit))
  while (( SECONDS < deadline )); do
    status="$(docker inspect "$container" --format '{{if .State.Health}}{{.State.Health.Status}}{{else}}no-healthcheck{{end}}' 2>/dev/null || printf '')"
    if [ "$status" = "$want" ]; then return 0; fi
    if [ "$status" = "no-healthcheck" ]; then
      docker inspect "$container" --format '{{json .State.Health}}' 2>/dev/null || true
      fail "$container carries no healthcheck"
    fi
    sleep 3
  done
  docker inspect "$container" --format '{{json .State.Health}}' 2>/dev/null || true
  fail "$container did not reach $want within ${limit}s (last observed: $status)"
}

# ---- subcommands (the workflow's thin bookkeeping lanes) ---------------------

cmd="${1:-}"
case "$cmd" in
  init)
    mrun init --commit "$(git rev-parse HEAD 2>/dev/null || printf unknown)" \
      --run-id "${GITHUB_RUN_ID:-local}"
    ;;
  static)
    mrun set-static "${2:?static requires PASS|FAIL}"
    ;;
  registry)
    mrun set-registry "${2:?registry requires granted-anonymous|granted-credentials|denied|unknown}"
    ;;
  skip-matrix)
    mrun skip-matrix --reason "${2:?skip-matrix requires a reason code}"
    ;;
  summary)
    mrun summary
    ;;
  ""|matrix)
    main_matrix() {
      RUN_KEY="$(harn09_run_key "${GITHUB_RUN_ID:-local}")"
      PROJECT="$(harn09_project_for "$RUN_KEY")"
      NEG_PROJECT="$(harn09_neg_project_for "$PROJECT")"
      MINIO_C="$(harn09_container_for "$PROJECT" minio)"
      INIT_C="$(harn09_container_for "$PROJECT" createbuckets)"
      NEG_MINIO_C="$(harn09_container_for "$NEG_PROJECT" minio)"
      NEG_INIT_C="$(harn09_container_for "$NEG_PROJECT" createbuckets)"
      for NAME in "$MINIO_C" "$INIT_C" "$NEG_MINIO_C" "$NEG_INIT_C"; do
        harn09_name_ok "$NAME" \
          || { printf '[harn09][FAIL] derived container name violates the Docker constraints: %s\n' "$NAME" >&2; exit 1; }
      done
      log "run-scoped isolation: project=$PROJECT negative=$NEG_PROJECT"
      log "run-scoped container names: $MINIO_C / $INIT_C (negative: $NEG_MINIO_C / $NEG_INIT_C)"

      TMP_DIR="$(mktemp -d "${RUNNER_TEMP:-${TMPDIR:-/tmp}}/harn09.XXXXXX")"
      OVERRIDE="$TMP_DIR/compose.override.yml"
      NEG_OVERRIDE="$TMP_DIR/compose.negative.yml"
      harn09_emit_override "$MINIO_C" "$INIT_C" normal > "$OVERRIDE"
      harn09_emit_override "$NEG_MINIO_C" "$NEG_INIT_C" negative > "$NEG_OVERRIDE"

      MINIO_USER="${FONTMARKET_HARNESS_MINIO_USER:-fontmarket-harness}"
      MINIO_PASS="${FONTMARKET_HARNESS_MINIO_PASSWORD:-fontmarket-harness-secret}"
      OBS_FILE="$EVIDENCE_DIR/dependency-observations.jsonl"

      # every project operation routes through these wrappers — project + base + override
      dc()    { docker compose -p "$PROJECT"    -f "$COMPOSE_FILE" -f "$OVERRIDE" "$@"; }
      dcneg() { docker compose -p "$NEG_PROJECT" -f "$COMPOSE_FILE" -f "$NEG_OVERRIDE" "$@"; }

      # shellcheck disable=SC2329  # cleanup is invoked via the EXIT trap below
      cleanup() { # runs on success, failure, signal and early exit
        local rc=$?
        local cok=0
        {
          printf '[harn09][cleanup] begin (primary exit rc=%s)\n' "$rc"
          if dc down --remove-orphans --volumes >/dev/null 2>&1; then
            printf '[harn09][cleanup] project down OK\n'
          else cok=1; printf '[harn09][cleanup] WARN: project down failed\n'; fi
          if dcneg down --remove-orphans --volumes >/dev/null 2>&1; then
            printf '[harn09][cleanup] negative project down OK\n'
          else cok=1; printf '[harn09][cleanup] WARN: negative project down failed\n'; fi
          if rm -rf "$TMP_DIR"; then
            printf '[harn09][cleanup] temp override dir removed\n'
          else cok=1; printf '[harn09][cleanup] WARN: temp dir removal failed\n'; fi
          if harn09_validate_jsonl "$OBS_FILE" >/dev/null 2>&1; then
            printf '[harn09][cleanup] observation JSONL valid\n'
          else cok=1; printf '[harn09][cleanup] WARN: observation JSONL invalid/missing\n'; fi
          printf '[harn09][cleanup] end (cleanup %s)\n' "$([ "$cok" -eq 0 ] && printf OK || printf FAILED)"
        } >> "$EVIDENCE_DIR/cleanup.log" 2>&1 || true
        mrun set-cleanup "$([ "$cok" -eq 0 ] && printf OK || printf FAILED)" >/dev/null 2>&1 || true
        mrun finalize >/dev/null 2>&1 || true
        return "$rc"
      }
      trap cleanup EXIT
      trap 'exit 129' HUP
      trap 'exit 130' INT
      trap 'exit 143' TERM

      [ -f "$COMPOSE_FILE" ] \
        || { printf '[harn09][FAIL] run from the repository root (%s not found)\n' "$COMPOSE_FILE" >&2; exit 1; }
      mkdir -p "$EVIDENCE_DIR"
      : > "$OBS_FILE"
      : > "$EVIDENCE_DIR/cleanup.log"
      if ! command -v docker >/dev/null 2>&1; then
        log "docker CLI unavailable — runtime matrix cannot execute (BLOCKED - DOCKER RUNTIME UNAVAILABLE; never simulated)"
        mrun skip-matrix --reason DOCKER_RUNTIME_UNAVAILABLE >/dev/null 2>&1 || true
        exit 1
      fi

      # ---- H09-T01: the exact pinned images --------------------------------
      CURRENT_TEST="H09-T01"
      log "H09-T01: pulling the exact pinned images"
      docker pull "$MINIO_IMAGE"
      docker pull "$MC_IMAGE"
      {
        docker image inspect "$MINIO_IMAGE" \
          --format 'minio ID={{.Id}} DIGESTS={{json .RepoDigests}} ENTRYPOINT={{json .Config.Entrypoint}} CMD={{json .Config.Cmd}}'
        docker image inspect "$MC_IMAGE" \
          --format 'mc ID={{.Id}} DIGESTS={{json .RepoDigests}}'
      } > "$EVIDENCE_DIR/image-inspect.log"
      mrun set-test H09-T01 PASS >/dev/null

      # ---- H09-T02 + H09-T03: mc + built-in local alias, in the exact image -
      CURRENT_TEST="H09-T02"
      log "H09-T02/T03: mc executable + the built-in local alias inside the server image"
      OUT="$(docker run --rm --entrypoint /bin/sh "$MINIO_IMAGE" -c '
        command -v mc && mc --version && mc alias list
      ' 2>&1)" || fail "H09-T02: mc is not executable inside the pinned server image: $OUT"
      printf '%s\n' "$OUT" >> "$EVIDENCE_DIR/image-inspect.log"
      grep -q 'mc version' <<<"$OUT" || fail "H09-T02: unexpected mc --version output: $OUT"
      grep -q 'local' <<<"$OUT" || fail "H09-T03: the built-in local alias is missing: $OUT"
      grep -q 'localhost:9000' <<<"$OUT" || fail "H09-T03: the local alias does not target localhost:9000: $OUT"
      mrun set-test H09-T02 PASS >/dev/null
      mrun set-test H09-T03 PASS >/dev/null
      log "H09-T02/T03: PASS (mc present in-image; built-in local alias -> http://localhost:9000)"

      # ---- H09-T05 + T06 (RF-02): concurrent start, dependency gating proven -
      CURRENT_TEST="H09-T05"
      log "H09-T05/T06: ONE concurrent up of minio + createbuckets — the withholding is observed, not assumed"
      dc config --quiet
      HEALTHY_TS=""
      VIOLATION_SEEN=0
      dc up -d minio createbuckets &
      UP_PID=$!
      deadline=$((SECONDS + 240))
      while (( SECONDS < deadline )); do
        TS="$(harn09_utc_now)"
        M_STATE="$(docker inspect "$MINIO_C" --format '{{.State.Status}}' 2>/dev/null || printf absent)"
        M_HEALTH="$(docker inspect "$MINIO_C" --format '{{if .State.Health}}{{.State.Health.Status}}{{else}}no-healthcheck{{end}}' 2>/dev/null || printf absent)"
        I_STATE="$(docker inspect "$INIT_C" --format '{{.State.Status}}' 2>/dev/null || printf absent)"
        I_STARTED="$(docker inspect "$INIT_C" --format '{{.State.StartedAt}}' 2>/dev/null || printf '')"
        harn09_observation_line "$TS" "$PROJECT" minio "$MINIO_C" "$M_STATE" "$M_HEALTH" '' '' poll observed >> "$OBS_FILE"
        harn09_observation_line "$TS" "$PROJECT" createbuckets "$INIT_C" "$I_STATE" n/a "$I_STARTED" '' poll observed >> "$OBS_FILE"
        if ! harn09_dep_invariant_ok "$I_STATE" "$M_HEALTH"; then
          # confirm with a second read so an interleaved flip cannot fake a violation
          M_HEALTH2="$(docker inspect "$MINIO_C" --format '{{if .State.Health}}{{.State.Health.Status}}{{else}}no-healthcheck{{end}}' 2>/dev/null || printf absent)"
          if ! harn09_dep_invariant_ok "$I_STATE" "$M_HEALTH2"; then
            harn09_observation_line "$TS" "$PROJECT" createbuckets "$INIT_C" "$I_STATE" "$M_HEALTH2" "$I_STARTED" '' DEP-A1 violation >> "$OBS_FILE"
            VIOLATION_SEEN=1
            break
          fi
        fi
        if [ -z "$HEALTHY_TS" ] && [ "$M_HEALTH" = "healthy" ]; then HEALTHY_TS="$TS"; fi
        if [ "$I_STATE" = "exited" ]; then break; fi
        sleep 2
      done
      [ "$VIOLATION_SEEN" -eq 0 ] || fail "H09-T06/DEP-A1: the initializer was observed started while minio was not yet healthy (see $OBS_FILE)"
      [ -n "$HEALTHY_TS" ] || fail "H09-T05/DEP-A2: minio did not become healthy within the bounded window (see $OBS_FILE)"
      wait "$UP_PID" || fail "H09-T05: the concurrent compose up failed (see the live-proof record)"
      mrun set-test H09-T05 PASS >/dev/null
      log "H09-T05: PASS (minio healthy at $HEALTHY_TS; initializer observed withheld until then)"

      # ---- H09-T04: the exact healthcheck's own probe exit codes ------------
      CURRENT_TEST="H09-T04"
      log "H09-T04: the healthcheck's own probe exit codes (the container health log)"
      docker inspect "$MINIO_C" --format '{{json .State.Health}}' > "$EVIDENCE_DIR/healthcheck-log.json"
      LAST_EXIT="$(docker inspect "$MINIO_C" --format '{{range .State.Health.Log}}{{println .ExitCode}}{{end}}' | tail -1)"
      [ "$LAST_EXIT" = "0" ] || fail "H09-T04: the last healthcheck probe exited $LAST_EXIT (expected 0)"
      mrun set-test H09-T04 PASS >/dev/null
      log "H09-T04: PASS (the last probe exit code is 0)"

      # ---- H09-T06 completion: exit 0 + marker + temporal ordering ----------
      CURRENT_TEST="H09-T06"
      INIT_STATE=""
      deadline=$((SECONDS + 60))
      while (( SECONDS < deadline )); do
        INIT_STATE="$(docker inspect "$INIT_C" --format '{{.State.Status}}' 2>/dev/null || printf '')"
        [ "$INIT_STATE" = "exited" ] && break
        sleep 2
      done
      [ "$INIT_STATE" = "exited" ] || fail "H09-T06: createbuckets did not exit within 60s (state: $INIT_STATE)"
      INIT_RC="$(docker inspect "$INIT_C" --format '{{.State.ExitCode}}')"
      dc logs --no-color createbuckets > "$EVIDENCE_DIR/initializer.log" 2>&1 || true
      [ "$INIT_RC" = "0" ] || fail "H09-T06/DEP-A3: createbuckets exited $INIT_RC (see initializer.log)"
      grep -q 'harness bucket ready' "$EVIDENCE_DIR/initializer.log" \
        || fail "H09-T06/DEP-A3: the initializer's success line is missing (see initializer.log)"
      INIT_STARTED="$(docker inspect "$INIT_C" --format '{{.State.StartedAt}}')"
      HEALTH_TS="$(python3 - "$EVIDENCE_DIR/healthcheck-log.json" <<'PY'
import json, sys
h = json.load(open(sys.argv[1]))
first_ok = None
for e in h.get("Log") or []:
    if e.get("ExitCode") == 0 and first_ok is None:
        first_ok = e.get("Start")
print(first_ok or "")
PY
)"
      [ -n "$HEALTH_TS" ] || fail "H09-T06/DEP-A4: no passing health probe recorded before the initializer start"
      if harn09_ts_ge "$(harn09_ts_trunc "$INIT_STARTED")" "$(harn09_ts_trunc "$HEALTH_TS")"; then
        harn09_observation_line "$(harn09_utc_now)" "$PROJECT" createbuckets "$INIT_C" exited healthy "$INIT_STARTED" "$INIT_RC" DEP-A4 ok >> "$OBS_FILE"
      else
        harn09_observation_line "$(harn09_utc_now)" "$PROJECT" createbuckets "$INIT_C" exited healthy "$INIT_STARTED" "$INIT_RC" DEP-A4 violation >> "$OBS_FILE"
        fail "H09-T06/DEP-A4: the initializer StartedAt ($INIT_STARTED) precedes the first passing health probe ($HEALTH_TS)"
      fi
      mrun set-test H09-T06 PASS >/dev/null
      log "H09-T06: PASS (withheld until healthy — DEP-A1 clean; exit 0; marker present; StartedAt $INIT_STARTED >= first passing probe $HEALTH_TS)"
      log "DEP evidence limitation (recorded honestly): temporal proof = poll observations + Docker inspect StartedAt/health-log timestamps; no docker-events stream was captured"

      # ---- H09-T07: bucket existence + anonymous access policy --------------
      CURRENT_TEST="H09-T07"
      log "H09-T07: bucket verification through a fresh mc client container"
      MAIN_NET="$(docker inspect "$MINIO_C" --format '{{range $k,$v := .NetworkSettings.Networks}}{{$k}}{{end}}')"
      [ -n "$MAIN_NET" ] || fail "H09-T07: the project network could not be discovered"
      docker run --rm --network "$MAIN_NET" \
        -e FONTMARKET_HARNESS_MINIO_USER="$MINIO_USER" \
        -e FONTMARKET_HARNESS_MINIO_PASSWORD="$MINIO_PASS" \
        --entrypoint /bin/sh "$MC_IMAGE" -c '
        set -eu
        mc alias set harness http://minio:9000 "$FONTMARKET_HARNESS_MINIO_USER" "$FONTMARKET_HARNESS_MINIO_PASSWORD" >/dev/null
        echo "--- mc ls harness/ ---"
        mc ls harness/
        echo "--- mc stat harness/fontmarket-harness ---"
        mc stat harness/fontmarket-harness
        echo "--- anonymous policy ---"
        mc anonymous get harness/fontmarket-harness
      ' > "$EVIDENCE_DIR/bucket-verification.log" 2>&1 \
        || { cat "$EVIDENCE_DIR/bucket-verification.log"; fail "H09-T07: bucket verification failed"; }
      grep -q 'fontmarket-harness' "$EVIDENCE_DIR/bucket-verification.log" \
        || fail "H09-T07: the harness bucket was not listed"
      grep -qi 'none' "$EVIDENCE_DIR/bucket-verification.log" \
        || fail "H09-T07: the anonymous access policy is not none"
      mrun set-test H09-T07 PASS >/dev/null
      log "H09-T07: PASS (bucket present; anonymous access none)"

      # ---- H09-T08: restart persistence -------------------------------------
      CURRENT_TEST="H09-T08"
      log "H09-T08: restart with the persistent volume"
      docker restart "$MINIO_C"
      wait_health "$MINIO_C" healthy 180
      docker run --rm --network "$MAIN_NET" \
        -e FONTMARKET_HARNESS_MINIO_USER="$MINIO_USER" \
        -e FONTMARKET_HARNESS_MINIO_PASSWORD="$MINIO_PASS" \
        --entrypoint /bin/sh "$MC_IMAGE" -c '
        set -eu
        mc alias set harness http://minio:9000 "$FONTMARKET_HARNESS_MINIO_USER" "$FONTMARKET_HARNESS_MINIO_PASSWORD" >/dev/null
        mc ls harness/ | grep fontmarket-harness
        echo "bucket still present after the restart"
      ' > "$EVIDENCE_DIR/restart-verification.log" 2>&1 \
        || { cat "$EVIDENCE_DIR/restart-verification.log"; fail "H09-T08: the bucket did not survive the restart"; }
      mrun set-test H09-T08 PASS >/dev/null
      log "H09-T08: PASS (healthy again; bucket persisted)"

      # the main project is torn down before the negative control — the two
      # projects never share a name (run-scoped on BOTH sides)
      dc down --remove-orphans --volumes >/dev/null 2>&1 || true

      # ---- H09-T10: negative control (state + StartedAt + marker + bucket) --
      CURRENT_TEST="H09-T10"
      log "H09-T10: negative control — a deliberately failing healthcheck must keep createbuckets withheld"
      : > "$EVIDENCE_DIR/negative-control.log"
      dcneg config --quiet
      # the bounded wait wraps an exec helper — a shell function cannot be
      # passed to the external `timeout` command (the baseline's latent bug,
      # fixed here); the helper execs the Compose CLI so timeout's signal
      # reaches the waiting process directly.
      NEG_UP_HELPER="$TMP_DIR/neg-up.sh"
      printf '#!/usr/bin/env bash\nset -Eeuo pipefail\nexec %s compose -p %q -f %q -f %q up -d minio createbuckets\n' \
        docker "$NEG_PROJECT" "$COMPOSE_FILE" "$NEG_OVERRIDE" > "$NEG_UP_HELPER"
      chmod +x "$NEG_UP_HELPER"
      NEG_RC=0
      timeout 90 bash "$NEG_UP_HELPER" || NEG_RC=$?
      printf '[harn09] negative-control compose exit rc=%s (recorded; the assertions below are the STATE evidence — never the exit code alone)\n' "$NEG_RC" >> "$EVIDENCE_DIR/negative-control.log"
      [ "$NEG_RC" -ne 0 ] || fail "H09-T10: the compose up unexpectedly returned rc=0 while minio could never become healthy"
      wait_health "$NEG_MINIO_C" unhealthy 90
      log "H09-T10/NEG-A1: the forced healthcheck reports unhealthy"
      TS="$(harn09_utc_now)"
      NI_STATE="$(docker inspect "$NEG_INIT_C" --format '{{.State.Status}}' 2>/dev/null || printf absent)"
      NI_STARTED="$(docker inspect "$NEG_INIT_C" --format '{{.State.StartedAt}}' 2>/dev/null || printf '')"
      harn09_observation_line "$TS" "$NEG_PROJECT" createbuckets "$NEG_INIT_C" "$NI_STATE" unhealthy "$NI_STARTED" '' NEG-A2 "$(harn09_withheld_ok "$NI_STATE" "$NI_STARTED" && printf withheld || printf started)" >> "$OBS_FILE"
      harn09_withheld_ok "$NI_STATE" "$NI_STARTED" \
        || fail "H09-T10/NEG-A2: the initializer was started while minio was unhealthy (state=$NI_STATE StartedAt=$NI_STARTED)"
      NEG_LOGS="$(docker logs "$NEG_INIT_C" 2>&1 || printf '(no logs: the container never started)')"
      printf '%s\n' "$NEG_LOGS" >> "$EVIDENCE_DIR/negative-control.log"
      if grep -q 'harness bucket ready' <<<"$NEG_LOGS"; then
        fail "H09-T10/NEG-A3: the initializer entrypoint executed (marker present) while minio was unhealthy"
      fi
      NEG_NET="$(docker inspect "$NEG_MINIO_C" --format '{{range $k,$v := .NetworkSettings.Networks}}{{$k}}{{end}}')"
      [ -n "$NEG_NET" ] || fail "H09-T10/NEG-A4: the negative project network could not be discovered"
      BUCKET_LS="$(docker run --rm --network "$NEG_NET" \
        -e FONTMARKET_HARNESS_MINIO_USER="$MINIO_USER" \
        -e FONTMARKET_HARNESS_MINIO_PASSWORD="$MINIO_PASS" \
        --entrypoint /bin/sh "$MC_IMAGE" -c '
          set -eu
          mc alias set neg http://'"$NEG_MINIO_C"':9000 "$FONTMARKET_HARNESS_MINIO_USER" "$FONTMARKET_HARNESS_MINIO_PASSWORD" >/dev/null
          mc ls neg/ || true
        ' 2>&1)" || fail "H09-T10/NEG-A4: the standalone bucket probe could not reach the negative minio"
      printf '%s\n' "$BUCKET_LS" >> "$EVIDENCE_DIR/negative-control.log"
      if grep -q 'fontmarket-harness' <<<"$BUCKET_LS"; then
        fail "H09-T10/NEG-A4: the bucket side effect exists although the initializer never ran"
      fi
      mrun set-test H09-T10 PASS >/dev/null
      log "H09-T10: PASS (initializer withheld: state=$NI_STATE, zero StartedAt, no marker, no bucket)"

      # ---- evidence integrity + runtime verdict ----------------------------
      harn09_validate_jsonl "$OBS_FILE" \
        || fail "the dependency-observations JSONL is invalid (evidence integrity)"
      mrun set-runtime EXECUTED >/dev/null
      mrun finalize >/dev/null
      log "HARN-09 live proof matrix: ALL PASS (run-scoped isolation; dependency evidence in $OBS_FILE)"
      exit 0
    }
    main_matrix
    ;;
  *)
    printf 'usage: %s [init|static PASS|FAIL|registry STATUS|skip-matrix REASON|summary|matrix]\n' "$0" >&2
    exit 2
    ;;
esac
