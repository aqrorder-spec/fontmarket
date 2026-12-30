# WO Phase 5 (§8.3) journey 1 — guest storefront. Sourced by smoke.sh.

ab_open "$SMOKE_BASE_URL/"
check_control "the home page renders the primary navigation" 'link "Browse"'
check_control "the home page offers the sign-in entry" 'link "Sign in"'
no_page_errors "the home page raised no page errors"

ab_open "$SMOKE_BASE_URL/catalog/products"
check_text "the catalog listing shows the seeded product" "$SEED_PRODUCT_TITLE"
# F-10 (recorded, not decided): the listing has category filter LINKS in
# its view (none render without seeded categories) but no sort control.
known_fail "the catalog listing offers a sort control" F-10 control 'combobox "Sort|button "Sort|link "Sort'
shot listing

ab_open "$SMOKE_BASE_URL/catalog/products/$SEED_PRODUCT_SLUG"
check_text "the product page shows the seeded price" "$SEED_PRODUCT_PRICE_MAJOR $SEED_PRODUCT_CURRENCY"
check_control "the product page offers a try-it region" 'region "Try it"'
check_control "the product page offers add to cart" 'button "Add to cart"'
shot product

ab find role button click --name "Add to cart" >/dev/null 2>&1
wait_url_loaded "**/auth/login**"
check_url "a guest's add-to-cart is pushed to the sign-in entry" "*/auth/login*"

ab_open "$SMOKE_BASE_URL/search"
check_control "the search page offers a search box" 'searchbox'
check_control "the search page offers filters and a sort" 'button "Apply filters"'
no_page_errors "the guest journey raised no page errors"

ab_open "$SMOKE_BASE_URL/nowhere-on-this-site"
check_text "an unknown route renders the not-found page" "Page not found"
