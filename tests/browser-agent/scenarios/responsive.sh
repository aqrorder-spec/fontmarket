# WO Phase 5 (§8.3) journey 5 — responsive smoke at desktop 1440x900 and
# mobile 390x844: no horizontal overflow (scrollWidth <= innerWidth), the
# primary actions present, one screenshot per page per size.

# F-20 (recorded, not decided): the primary navigation links neither wrap nor
# collapse, so every page overflows a 390px viewport; desktop sizes fit.
mobile_fit() { # page label
    if [ "$2" = mobile ]; then
        known_fail_js "$1 fits the mobile viewport" F-20 'document.documentElement.scrollWidth > window.innerWidth'
    else
        check_fit "$1 fits the $2 viewport"
    fi
}

check_fit() { # step
    local r
    r=$(js_json <<'JS'
(() => JSON.stringify({inner: window.innerWidth, scroll: document.documentElement.scrollWidth}))()
JS
)
    if [ "$(json_get "$r" scroll)" -le "$(json_get "$r" inner)" ]; then
        log_step "$1" PASS "scrollWidth $(json_get "$r" scroll) <= innerWidth $(json_get "$r" inner)"
    else
        log_step "$1" FAIL "scrollWidth $(json_get "$r" scroll) > innerWidth $(json_get "$r" inner)"
    fi
}

# Launch the session first: a viewport set before the browser exists is ignored.
ab_open "$SMOKE_BASE_URL/"

for size in "1440 900 desktop" "390 844 mobile"; do
    read -r width height label <<<"$size"
    ab set viewport "$width" "$height" >/dev/null 2>&1

    ab_open "$SMOKE_BASE_URL/"
    mobile_fit "the home page" "$label"
    shot "home-$label"

    ab_open "$SMOKE_BASE_URL/catalog/products"
    mobile_fit "the catalog listing" "$label"
    check_text "the catalog listing shows the product at $label" "$SEED_PRODUCT_TITLE"
    shot "listing-$label"

    ab_open "$SMOKE_BASE_URL/catalog/products/$SEED_PRODUCT_SLUG"
    mobile_fit "the product page" "$label"

    check_control "the product page offers add to cart at $label" 'button "Add to cart"'
    shot "product-$label"
done
no_page_errors "the responsive journey raised no page errors"
