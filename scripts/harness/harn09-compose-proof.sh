#!/usr/bin/env bash
# HARN-09 live proof matrix — executes ONLY when the exact pinned MinIO
# images are pullable on this runner (see .github/workflows/harness-harn09.yml,
# the gate that invokes this script).
#
# Proof matrix (the HARN-09 deep-audit attachment §4.2, adapted to this
# repository's CI conventions per its §4.3 guidance):
#   H09-T01  the exact pinned images are pulled; identity/digests recorded
#   H09-T02  `mc` is an executable INSIDE the server image (PATH lookup)
#   H09-T03  the built-in `local` alias resolves on a fresh MC config
#   H09-T04  the exact healthcheck command's last probe exits 0 (health log)
#   H09-T05  minio transitions to healthy inside a bounded window
#   H09-T06  createbuckets runs only after service_healthy and exits 0
#   H09-T07  the harness bucket exists + the anonymous access policy is none
#   H09-T08  a restart with the persistent volume keeps bucket + health
#   H09-T10  negative control: a failing healthcheck keeps the initializer
#            blocked (the service_healthy gate is fail-closed, not cosmetic)
#
# Isolation: the Compose project is dedicated (-p fontmarket-harn09-<run id>)
# and torn down with --volumes on its OWN project only — never a developer's
# default fontmarket-local-harness project or volumes.
set -Eeuo pipefail

COMPOSE_FILE="deploy/local-harness/docker-compose.yml"
MINIO_IMAGE="quay.io/minio/minio:RELEASE.2025-10-15T17-29-55Z"
MC_IMAGE="quay.io/minio/mc:RELEASE.2025-08-13T08-35-41Z"
PROJECT="fontmarket-harn09-${GITHUB_RUN_ID:-local}"
NEG_PROJECT="${PROJECT}-neg"
NEG_OVERRIDE="build-harn09-negative-override.yml"

log()  { printf '[harn09] %s\n' "$*"; }
fail() { printf '[harn09][FAIL] %s\n' "$*" >&2; exit 1; }

dc()    { docker compose -p "$PROJECT" -f "$COMPOSE_FILE" "$@"; }
dcneg() { docker compose -p "$NEG_PROJECT" -f "$COMPOSE_FILE" -f "$NEG_OVERRIDE" "$@"; }

cleanup() {
  dc down --remove-orphans --volumes >/dev/null 2>&1 || true
  dcneg down --remove-orphans --volumes >/dev/null 2>&1 || true
  rm -f "$NEG_OVERRIDE"
}
trap cleanup EXIT

[ -f "$COMPOSE_FILE" ] || fail "run from the repository root ($COMPOSE_FILE not found)"

wait_health() { # $1 = container name, $2 = expected status, $3 = seconds
  local container="$1" want="$2" limit="$3" status=""
  local deadline=$((SECONDS + limit))
  while (( SECONDS < deadline )); do
    status="$(docker inspect "$container" --format '{{if .State.Health}}{{.State.Health.Status}}{{else}}no-healthcheck{{end}}' 2>/dev/null || true)"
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

# ---- H09-T01: the exact pinned images --------------------------------------
log "H09-T01: pulling the exact pinned images"
docker pull "$MINIO_IMAGE"
docker pull "$MC_IMAGE"
docker image inspect "$MINIO_IMAGE" \
  --format 'minio ID={{.Id}} DIGESTS={{json .RepoDigests}} ENTRYPOINT={{json .Config.Entrypoint}} CMD={{json .Config.Cmd}}'
docker image inspect "$MC_IMAGE" \
  --format 'mc ID={{.Id}} DIGESTS={{json .RepoDigests}}'

# ---- H09-T02 + H09-T03: mc + the built-in local alias, in the exact image --
log "H09-T02/T03: mc executable + the built-in local alias inside the server image"
OUT="$(docker run --rm --entrypoint /bin/sh "$MINIO_IMAGE" -c '
  command -v mc &&
  mc --version &&
  mc alias list
' 2>&1)" || fail "H09-T02: mc is not executable inside the pinned server image: $OUT"
printf '%s\n' "$OUT" > build-harn09-mc-in-image.log
grep -q 'mc version' build-harn09-mc-in-image.log || fail "H09-T02: unexpected mc --version output: $OUT"
grep -q 'local' build-harn09-mc-in-image.log || fail "H09-T03: the built-in local alias is missing: $OUT"
grep -q 'localhost:9000' build-harn09-mc-in-image.log || fail "H09-T03: the local alias does not target localhost:9000: $OUT"
log "H09-T02/T03: PASS (mc present in-image; built-in local alias -> http://localhost:9000)"

# ---- H09-T05: healthy transition in the isolated project -------------------
log "H09-T05: isolated Compose project; minio -> healthy within the retry window"
dc config --quiet
dc up -d minio
wait_health fontmarket-minio healthy 180
log "H09-T05: PASS (minio reached healthy)"

# ---- H09-T04: the exact healthcheck command's own exit codes ---------------
log "H09-T04: the healthcheck's own probe exit codes (the container health log)"
docker inspect fontmarket-minio \
  --format '{{range .State.Health.Log}}{{println .Start "exit=" .ExitCode .Output}}{{end}}' \
  > build-harn09-health-log.txt
tail -3 build-harn09-health-log.txt
LAST_EXIT="$(docker inspect fontmarket-minio \
  --format '{{range .State.Health.Log}}{{println .ExitCode}}{{end}}' | tail -1)"
[ "$LAST_EXIT" = "0" ] || fail "H09-T04: the last healthcheck probe exited $LAST_EXIT (expected 0)"
log "H09-T04: PASS (the last probe exit code is 0)"

# ---- H09-T06: the dependent initializer runs only after health ------------
log "H09-T06: createbuckets after service_healthy"
dc up -d createbuckets
INIT_STATE=""
deadline=$((SECONDS + 60))
while (( SECONDS < deadline )); do
  INIT_STATE="$(docker inspect fontmarket-minio-init --format '{{.State.Status}}' 2>/dev/null || true)"
  [ "$INIT_STATE" = "exited" ] && break
  sleep 3
done
[ "$INIT_STATE" = "exited" ] || fail "H09-T06: createbuckets did not exit within 60s (state: $INIT_STATE)"
INIT_RC="$(docker inspect fontmarket-minio-init --format '{{.State.ExitCode}}')"
if [ "$INIT_RC" != "0" ]; then
  dc logs --no-color createbuckets > build-harn09-createbuckets.log 2>&1 || true
  fail "H09-T06: createbuckets exited $INIT_RC (see build-harn09-createbuckets.log)"
fi
dc logs --no-color createbuckets > build-harn09-createbuckets.log 2>&1 || true
grep -q 'harness bucket ready' build-harn09-createbuckets.log || fail "H09-T06: the initializer's success line is missing"
log "H09-T06: PASS (createbuckets exit 0, after healthy)"

# ---- H09-T07: bucket existence + anonymous access policy -------------------
log "H09-T07: bucket verification through a fresh mc client container"
dc run --rm --entrypoint /bin/sh createbuckets -c '
  set -eu
  mc alias set harness http://minio:9000 "$FONTMARKET_HARNESS_MINIO_USER" "$FONTMARKET_HARNESS_MINIO_PASSWORD" >/dev/null
  echo "--- mc ls harness/ ---"
  mc ls harness/
  echo "--- mc stat harness/fontmarket-harness ---"
  mc stat harness/fontmarket-harness
  echo "--- anonymous policy ---"
  mc anonymous get harness/fontmarket-harness
' > build-harn09-bucket-verification.log 2>&1 || { cat build-harn09-bucket-verification.log; fail "H09-T07: bucket verification failed"; }
cat build-harn09-bucket-verification.log
grep -q 'fontmarket-harness' build-harn09-bucket-verification.log || fail "H09-T07: the harness bucket was not listed"
grep -qi 'none' build-harn09-bucket-verification.log || fail "H09-T07: the anonymous access policy is not none"
log "H09-T07: PASS (bucket present; anonymous access none)"

# ---- H09-T08: restart persistence ------------------------------------------
log "H09-T08: restart with the persistent volume"
docker restart fontmarket-minio
wait_health fontmarket-minio healthy 180
dc run --rm --entrypoint /bin/sh createbuckets -c '
  set -eu
  mc alias set harness http://minio:9000 "$FONTMARKET_HARNESS_MINIO_USER" "$FONTMARKET_HARNESS_MINIO_PASSWORD" >/dev/null
  mc ls harness/ | grep fontmarket-harness
  echo "bucket still present after the restart"
' > build-harn09-restart.log 2>&1 || { cat build-harn09-restart.log; fail "H09-T08: the bucket did not survive the restart"; }
cat build-harn09-restart.log
log "H09-T08: PASS (healthy again; bucket persisted)"

# the main project is done — tear it down before the negative control so the
# fixed container names never collide between the two projects
dc down --remove-orphans --volumes >/dev/null 2>&1 || true

# ---- H09-T10: negative control (failing healthcheck blocks the initializer) -
log "H09-T10: negative control — a deliberately failing healthcheck must block createbuckets"
cat > "$NEG_OVERRIDE" <<'YAML'
services:
  minio:
    container_name: fontmarket-minio-neg
    healthcheck:
      test: ["CMD", "false"]
      interval: 2s
      timeout: 1s
      retries: 3
      start_period: 1s
YAML
dcneg up -d minio
wait_health fontmarket-minio-neg unhealthy 60
log "H09-T10: the forced healthcheck reports unhealthy"
NEG_RC=0
timeout 90 dcneg up -d createbuckets || NEG_RC=$?
[ "$NEG_RC" -ne 0 ] || fail "H09-T10: createbuckets was NOT blocked by an unhealthy minio (rc=0)"
log "H09-T10: PASS (createbuckets blocked, up rc=$NEG_RC)"

log "HARN-09 live proof matrix: ALL PASS"
