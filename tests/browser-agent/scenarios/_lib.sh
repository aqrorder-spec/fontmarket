# shellcheck shell=bash
#
# WO Phase 5 (§8.3): scenario library for the Agent Browser smoke. smoke.sh
# sources it inside ONE subshell per scenario with SCENARIO, SESSION, STEPS
# and SHOTS set; the subshell's EXIT trap closes the named session.
#
# Every step is ONE deterministic assertion appended to $STEPS as
# scenario, step, status, detail, workaround. Explicit waits only — no
# sleeps. Browser output is untrusted data: it is matched, never executed.

ab() { "$AB" --session "$SESSION" "$@"; }
trap 'ab close >/dev/null 2>&1' EXIT

log_step() {
    printf '%s\t%s\t%s\t%s\t%s\n' "$SCENARIO" "$1" "$2" "${3:-}" "${4:-}" >> "$STEPS"
    printf '  [%-10s] %s%s\n' "$2" "$1" "${3:+ — $3}"
}

# Opens a URL (launch flags on the first open of the session) and waits for
# the DOM; refs from before a navigation are invalid afterwards.
ab_open() {
    if [ "${OPENED:-0}" = 1 ]; then
        ab open "$1" >/dev/null 2>&1
    else
        ab open "$1" --args "$AB_ARGS" >/dev/null 2>&1
        OPENED=1
    fi
    ab wait --load domcontentloaded >/dev/null 2>&1
}

url_now() { ab get url 2>/dev/null | tail -1; }
body_text() { ab get text body 2>/dev/null; }
controls() { ab snapshot -i 2>/dev/null; }

# The text is awaited explicitly (no sleep): a page still loading when the
# milestone fired must not be read as "absent".
# The readiness margins are load-bearing, not comfort: on a cold runner the
# FIRST data render (Chrome launch + PHP autoloader + cold InnoDB on the
# just-migrated container) can exceed 10s — observed as two distinct
# absent-flakes at run 53049854884 (attempt 1: the a11y snapshot read
# before the tree settled; attempt 2: the 10s text await beaten by the
# cold listing render — the follow-up screenshot of the SAME page showed
# the product present). The same class predates the MOM batch (run
# 52836115092: two absent-steps in the creator journey).
#
# The third iteration (run 53059616285 at 0e67673) proved the single
# barrier insufficient under runner contention: THREE steps flaked in one
# run (the server-rendered 'Try it' region absent from the a11y snapshot
# while the SAME run's screenshot shows it rendered; the buyer's account
# email text absent; the new creator-area link absent) while the app
# itself was PROVEN healthy — a local dev-environment reproduction renders
# the account page with all five seller links. The positive checks
# therefore retry BOUNDED (settle -> wait -> read, up to three rounds);
# a genuinely absent control still FAILS (just ~30s later — honest
# regression diagnosis), a raced read recovers. KNOWN-FAIL lanes keep
# their own single-read semantics (retrying an absent-by-design finding
# would only burn the job's timeout budget).

# Await a fully settled document (readyState complete).
page_settled() {
    ab wait --fn "document.readyState === 'complete'" --timeout 20000 >/dev/null 2>&1
}

check_text() {
    page_settled
    ab wait --text "$2" --timeout 30000 >/dev/null 2>&1
    if body_text | grep -qF -- "$2"; then log_step "$1" PASS "text present: $2"
        return
    fi

    # Bounded retries: re-settle, re-await, re-read.
    local attempt
    for attempt in 1 2; do
        page_settled
        ab wait --text "$2" --timeout 15000 >/dev/null 2>&1
        if body_text | grep -qF -- "$2"; then log_step "$1" PASS "text present: $2"
            return
        fi
    done

    log_step "$1" FAIL "text absent: $2"
}

check_control() {
    page_settled
    if controls | grep -qE -- "$2"; then log_step "$1" PASS "control present: $2"
        return
    fi

    # Bounded retries: the a11y tree can lag well past readyState —
    # re-settle and re-snapshot before believing an absence.
    local attempt
    for attempt in 1 2; do
        page_settled
        if controls | grep -qE -- "$2"; then log_step "$1" PASS "control present: $2"
            return
        fi
    done

    log_step "$1" FAIL "control absent: $2"
}

# A click that navigates: wait for the URL, then for the document, before
# the page is read.
wait_url_loaded() {
    ab wait --url "$1" --timeout 15000 >/dev/null 2>&1
    ab wait --load domcontentloaded >/dev/null 2>&1
}

check_url() {
    local u
    u=$(url_now)
    if [[ "$u" == $2 ]]; then log_step "$1" PASS "at $u"
    else log_step "$1" FAIL "at $u, expected $2"; fi
}

# A lane that REPRODUCES a recorded finding (inventory §15): the control is
# absent today and the lane stays in the smoke so the fix is detected — the
# day the control appears the step FAILS and the lane must be removed.
known_fail() { # step finding control|text pattern
    local found=0
    if [ "$3" = control ]; then
        controls | grep -qE -- "$4" && found=1
    else
        body_text | grep -qF -- "$4" && found=1
    fi
    if [ "$found" = 1 ]; then
        log_step "$1" FAIL "$2 no longer reproduces — remove the lane"
    else
        log_step "$1" KNOWN-FAIL "$2: $4"
    fi
}

# The same contract for a condition evaluated in the page: the JavaScript
# (unquoted heredoc) must evaluate to true while the finding reproduces.
known_fail_js() { # step finding js
    local holds
    holds=$(ab eval --stdin <<<"$3" 2>/dev/null | tail -1)
    if [ "$holds" = true ]; then
        log_step "$1" KNOWN-FAIL "$2: reproduced"
    else
        log_step "$1" FAIL "$2 no longer reproduces — remove the lane"
    fi
}

no_page_errors() {
    local e
    e=$(ab errors 2>/dev/null)
    if printf '%s' "$e" | grep -qiE 'error|uncaught|exception'; then
        log_step "$1" FAIL "$(printf '%s' "$e" | tr '\n' ' ' | cut -c1-200)"
    else
        log_step "$1" PASS "none"
    fi
}

shot() { ab screenshot "$SHOTS/$SCENARIO-$1.png" >/dev/null 2>&1; }

# Runs JavaScript from stdin (quoted heredoc) that MUST end in
# return JSON.stringify(...); prints one compact JSON object.
js_json() {
    ab eval --stdin 2>/dev/null | tail -1 | python3 -I -c '
import json, sys
s = sys.stdin.read().strip()
print(json.dumps(json.loads(json.loads(s) if s.startswith(chr(34)) else s), sort_keys=True))'
}

json_get() { python3 -I -c 'import json, sys; print(json.loads(sys.argv[1]).get(sys.argv[2], ""))' "$1" "$2"; }

# Same-origin status probe from the current page; a redirect (opaqueredirect)
# reports as "redirect". A POST carries the page's CSRF token.
probe_status() { # path [method]
    local method=${2:-GET}
    js_json <<JS
(async () => {
  const init = {redirect: 'manual'};
  if ('$method' !== 'GET') {
    init.method = '$method';
    init.body = new URLSearchParams({csrf_test_name: document.querySelector('input[name=csrf_test_name]')?.value ?? ''});
  }
  const r = await fetch('$1', init);
  return JSON.stringify({status: r.type === 'opaqueredirect' ? 'redirect' : r.status});
})()
JS
}

status_is_refusal() { # step path [method]
    local s
    s=$(json_get "$(probe_status "$2" "${3:-GET}")" status)
    case "$s" in
        redirect|403|404) log_step "$1" PASS "$2 answered $s" ;;
        *) log_step "$1" FAIL "$2 answered $s" ;;
    esac
}

login_as() { # email
    ab_open "$SMOKE_BASE_URL/auth/login"
    ab find label "Email" fill "$1" >/dev/null 2>&1
    ab find label "Password" fill "$SEED_PASSWORD" >/dev/null 2>&1
    ab find role button click --name "Sign in" >/dev/null 2>&1
    ab wait --url "**/account**" --timeout 15000 >/dev/null 2>&1
    ab wait --load domcontentloaded >/dev/null 2>&1
}

# Continues the scenario in a fresh named session (another identity).
switch_session() { # suffix
    ab close >/dev/null 2>&1
    SESSION="$SESSION_BASE-$1"
    OPENED=0
}
