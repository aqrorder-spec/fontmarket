# WO Phase 5 (§8.3) journey 4 — access control. Lanes are asserted from the
# page (same-origin fetch) so the answer is a status, not a rendered guess.
# F-16 (recorded, not decided): the creator READ surfaces render for a
# non-creator; the WRITE lane below asserts the refusal that does hold.

SESSION_BASE=$SESSION
login_as "$SEED_USERS_BUYER"
status_is_refusal "the admin area refuses a buyer" "/admin"
status_is_refusal "the admin audit refuses a buyer" "/admin/audit"

ab_open "$SMOKE_BASE_URL/creator/products/$SEED_DRAFT_ID/edit"
if url_now | grep -q "/creator/products/$SEED_DRAFT_ID/edit" && body_text | grep -qF "Edit product"; then
    log_step "the editor refuses a non-owner" FAIL "the editor opened at $(url_now)"
else
    log_step "the editor refuses a non-owner" PASS "at $(url_now)"
fi

create=$(js_json <<JS
(async () => {
  const r = await fetch('$SMOKE_BASE_URL/creator/products', {
    method: 'POST',
    body: new URLSearchParams({
      csrf_test_name: document.querySelector('input[name=csrf_test_name]')?.value ?? '',
      display_name: 'Access Probe Font', family_name: 'Access Probe Family',
      slug: 'access-probe-$RUN_SUFFIX', short_description: 'probe',
    }),
  });
  return JSON.stringify({url: r.url, refused: (await r.text()).includes('not allowed')});
})()
JS
)
if [ "$(json_get "$create" refused)" = True ]; then
    log_step "product creation refuses a buyer" PASS "the permission error is flashed" 
else
    log_step "product creation refuses a buyer" FAIL "$create"
fi
ab_open "$SMOKE_BASE_URL/creator/products"
if body_text | grep -qF "Access Probe Font"; then
    log_step "the refused creation left no product behind" FAIL "the buyer owns a product"
else
    log_step "the refused creation left no product behind" PASS "the list has no probe product"
fi

# --- guest -------------------------------------------------------------------
switch_session guest
ab_open "$SMOKE_BASE_URL/"
status_is_refusal "the library pushes a guest to sign in" "/account/library"
status_is_refusal "the download surface pushes a guest to sign in" "/account/downloads/$SEED_ENTITLEMENT_ID/latest"
status_is_refusal "the admin area pushes a guest to sign in" "/admin"

# --- another buyer ----------------------------------------------------------
switch_session other
login_as "$SEED_USERS_OTHER"
ab_open "$SMOKE_BASE_URL/account/library"
if body_text | grep -qF "$SEED_PRODUCT_TITLE"; then
    log_step "a foreign buyer's library does not list the buyer's license" FAIL "the seeded license is listed"
else
    log_step "a foreign buyer's library does not list the buyer's license" PASS "not listed"
fi
foreign=$(js_json <<JS
(async () => {
  const r = await fetch('$SMOKE_BASE_URL/account/library/$SEED_ENTITLEMENT_ID');
  return JSON.stringify({status: r.status, showsOrder: (await r.text()).includes('$SEED_BUYER_ORDER_NUMBER')});
})()
JS
)
if [ "$(json_get "$foreign" status)" = 200 ] && [ "$(json_get "$foreign" showsOrder)" = True ]; then
    log_step "a foreign buyer cannot open the buyer's license detail" FAIL "status 200 with the buyer's order number"
else
    log_step "a foreign buyer cannot open the buyer's license detail" PASS "status $(json_get "$foreign" status)"
fi
no_page_errors "the access journey raised no page errors"
