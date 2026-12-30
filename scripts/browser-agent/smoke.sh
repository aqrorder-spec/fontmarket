#!/usr/bin/env bash
#
# WO Phase 5 (§8): the Agent Browser smoke against the isolated application.
#
#   1. the application is served by scripts/browser-agent/router.php on an
#      isolated TEST database seeded by tests/browser-agent/SmokeSeedTest.php
#      (seed.json — never published: it carries the seeded test password);
#   2. every scenario runs in its own NAMED browser session (one identity
#      per session) and appends deterministic steps to steps.tsv;
#   3. scripts/browser-agent/normalize.py turns the steps into summary.json.
#
# Exit status: 1 when any step FAILED. KNOWN-FAIL steps reproduce a
# recorded finding (inventory §15) and do not fail the run; the day such
# a control appears the step FAILS and the lane must be removed.
#
# Local: a Chrome for Testing binary must be reachable — either on PATH,
# or through AGENT_BROWSER_EXECUTABLE_PATH (+ LD_LIBRARY_PATH for a
# user-space extraction). CI: .github/workflows/browser-agent-smoke.yml.

set -uo pipefail

ROOT=$(cd "$(dirname "$0")/../.." && pwd)
cd "$ROOT"

SMOKE_BASE_URL=${SMOKE_BASE_URL:-http://127.0.0.1:8089}
SMOKE_BASE_URL=${SMOKE_BASE_URL%/}
ENVIRONMENT=${ENVIRONMENT:-local}
RUN_ID=${RUN_ID:-$(date -u +%Y%m%dT%H%M%SZ)}
OUT=${OUT:-artifacts/browser-agent/runs/$RUN_ID}
SEED_FILE=${SEED_FILE:-artifacts/browser-agent/seed.json}
AB=$ROOT/node_modules/.bin/agent-browser
export AB_ARGS=${AB_ARGS:-"--no-sandbox,--disable-dev-shm-usage,--disable-gpu"}

if [ ! -x "$AB" ]; then
    echo "agent-browser is not installed: run npm ci (package-lock.json pins it)" >&2
    exit 2
fi

if [ ! -f "$SEED_FILE" ]; then
    echo "seed file missing: $SEED_FILE — run FONTMARKET_BROWSER_SEED=1 php vendor/bin/phpunit --filter SmokeSeedTest first" >&2
    exit 2
fi

# The seeded identities, as SEED_* shell variables (users.buyer -> SEED_USERS_BUYER).
while IFS=$'\t' read -r key value; do
    export "SEED_${key}"="$value"
done < <(python3 -I -c '
import json, sys
def walk(node, path):
    for k, v in node.items():
        if isinstance(v, dict):
            walk(v, path + k.upper() + "_")
        else:
            print(path + k.upper() + "\t" + str(v))
walk(json.load(open(sys.argv[1])), "")' "$SEED_FILE")

export SMOKE_BASE_URL RUN_SUFFIX="$RUN_ID"
STEPS=$OUT/steps.tsv
SHOTS=$OUT/screenshots
mkdir -p "$SHOTS"
: > "$STEPS"
export STEPS SHOTS

AB_VERSION=$("$AB" --version 2>/dev/null | tail -1)
echo "agent-browser ${AB_VERSION:-?} against $SMOKE_BASE_URL (environment=$ENVIRONMENT, run=$RUN_ID)"

for scenario in ${SCENARIOS:-guest buyer creator access responsive}; do
    echo "== $scenario"
    (
        SCENARIO=$scenario
        SESSION_BASE="fm-smoke-$scenario-$$"
        SESSION=$SESSION_BASE
        OPENED=0
        export SCENARIO SESSION_BASE SESSION
        # shellcheck source=/dev/null
        source tests/browser-agent/scenarios/_lib.sh
        # shellcheck source=/dev/null
        source "tests/browser-agent/scenarios/$scenario.sh"
    )
done

python3 -I scripts/browser-agent/normalize.py "$STEPS" \
    --environment "$ENVIRONMENT" --run-id "$RUN_ID" --base-url "$SMOKE_BASE_URL" \
    --tool-version "${AB_VERSION:-unknown}" > "$OUT/summary.json"

python3 -I -c '
import json, sys
s = json.load(open(sys.argv[1]))
print("steps: {passed} passed, {failed} failed, {known_fail} known-fail (recorded findings), {workaround} via workaround".format(**s["totals"]))
sys.exit(1 if s["totals"]["failed"] else 0)' "$OUT/summary.json"
