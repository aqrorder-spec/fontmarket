# WO Phase 5 (§8.3) journey 2 — buyer: library, download, cart, checkout.
# Three recorded findings make parts of the UI path impossible today; each
# is asserted as a KNOWN-FAIL lane and the journey continues through the
# production ROUTES from the page (in-page fetch), flagged workaround=true.

login_as "$SEED_USERS_BUYER"
check_url "the buyer signs in to the account page" "*/account"
check_text "the account page shows the buyer's email" "$SEED_USERS_BUYER"
shot account

# --- library --------------------------------------------------------------
ab_open "$SMOKE_BASE_URL/account/library"
check_text "the library lists the purchased license" "$SEED_PRODUCT_TITLE"
check_text "the library shows the license active" "Active"
shot library

ab find role link click --name "Details" >/dev/null 2>&1
ab wait --load domcontentloaded >/dev/null 2>&1
check_url "the library opens the license detail" "*/account/library/$SEED_ENTITLEMENT_ID"
check_text "the license detail shows the order number" "$SEED_BUYER_ORDER_NUMBER"
# F-12 (recorded, not decided): no download control reaches the delivery
# routes; the page says downloads arrive with "the delivery module".
known_fail "the license detail offers a download control" F-12 control 'button "Download|link "Download'
shot license-detail

download=$(js_json <<JS
(async () => {
  await fetch('$SMOKE_BASE_URL/account/downloads/$SEED_ENTITLEMENT_ID', {
    method: 'POST',
    redirect: 'manual',
    body: new URLSearchParams({csrf_test_name: document.querySelector('input[name=csrf_test_name]')?.value ?? ''}),
  });
  const r = await fetch('$SMOKE_BASE_URL/account/downloads/$SEED_ENTITLEMENT_ID/latest');
  const buf = await r.arrayBuffer();
  const sha = [...new Uint8Array(await crypto.subtle.digest('SHA-256', buf))].map(b => b.toString(16).padStart(2, '0')).join('');
  return JSON.stringify({status: r.status, length: buf.byteLength, sha256: sha});
})()
JS
)
if [ "$(json_get "$download" status)" = 200 ] && [ "$(json_get "$download" sha256)" = "$SEED_MASTER_SHA256" ]; then
    log_step "the delivery surface streams the purchased master" PASS "status 200, sha256 == seeded master" workaround
else
    log_step "the delivery surface streams the purchased master" FAIL "$download" workaround
fi

# --- cart and checkout ----------------------------------------------------
ab_open "$SMOKE_BASE_URL/catalog/products/$SEED_PRODUCT_SLUG"
ab find role button click --name "Add to cart" >/dev/null 2>&1
wait_url_loaded "**/cart**"
check_url "add to cart lands on the cart" "*/cart*"
check_text "the cart shows the product" "$SEED_PRODUCT_TITLE"
check_control "the cart line reads one unit" 'spinbutton "Quantity".*: 1$'
# F-9 (recorded, not decided): no view contains a checkout-start control.
known_fail "the cart offers a checkout control" F-9 control 'button "Checkout|link "Checkout'
shot cart

checkout_url=$(json_get "$(js_json <<JS
(async () => {
  const r = await fetch('$SMOKE_BASE_URL/checkout/sessions', {
    method: 'POST',
    body: new URLSearchParams({csrf_test_name: document.querySelector('input[name=csrf_test_name]')?.value ?? ''}),
  });
  return JSON.stringify({status: r.status, url: r.url});
})()
JS
)" url)

ab_open "$checkout_url"
case $(url_now) in
    */checkout/CO-*) log_step "a checkout session opens" PASS "$(url_now)" workaround ;;
    *) log_step "a checkout session opens" FAIL "at $(url_now)" workaround ;;
esac
check_text "the checkout page shows the confirm control" "Confirm and pay"
shot checkout

ab find role button click --name "Confirm and pay" >/dev/null 2>&1
wait_url_loaded "**pay-sandbox**"
check_url "confirming redirects to the payment sandbox" "*/webhooks/fake/pay-sandbox*"
# F-11 (recorded, not decided): the sandbox page can never find the session
# the confirm request created (in-memory state dies with the request).
known_fail "the sandbox page offers the simulate controls" F-11 control 'button "Simulate success'
shot sandbox

ab_open "$SMOKE_BASE_URL/checkout/$(basename "$checkout_url")/return"
check_text "the return page reports the order placed" "Order placed"
check_text "the return page shows the payment as not confirmed" "not confirmed yet"
ab_open "$SMOKE_BASE_URL/account/orders"
check_text "the orders page renders" "Your orders"
no_page_errors "the buyer journey raised no page errors"
