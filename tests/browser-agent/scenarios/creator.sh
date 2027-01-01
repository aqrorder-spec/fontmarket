# WO Phase 5 (§8.3) journey 3 — creator: product list, editor, save, assets,
# upload page. The editor (F-15) and its form action (F-17) were fixed in
# this phase; the journey exercises the real save so a regression fails.

login_as "$SEED_USERS_CREATOR"
check_url "the creator signs in to the account page" "*/account"
# F-14 CLOSED by MOM-04 (dynamic navigation): the account page now
# renders the projected seller entries server-side — the known-fail lane
# retired per the smoke policy (the day the control appears, the lane
# becomes a real check).
check_control "the account page links the creator area (F-14 closed by MOM-04)" 'link "My products"'
shot account

ab_open "$SMOKE_BASE_URL/creator/products"
check_text "the creator lists their products" "Your products"
check_text "the draft is listed" "$SEED_DRAFT_TITLE"
check_text "the published product is listed" "$SEED_PRODUCT_TITLE"
check_control "the creator can start a new product" 'link "New font family product"'
shot products

# --- editor: open (F-15), save through the real form (F-17) ---------------
ab_open "$SMOKE_BASE_URL/creator/products/$SEED_DRAFT_ID/edit"
check_text "the editor opens" "Edit product"
check_control "the editor is prefilled with the draft" "textbox \"Display name\".*: $SEED_DRAFT_TITLE"
check_control "the editor targets the absolute update path" 'button "Save details"'
shot editor

renamed="Smoke Renamed $RUN_SUFFIX"
ab find label "Display name" fill "$renamed" >/dev/null 2>&1
# The POST navigates to the same URL: a marker on the OLD document tells the
# two apart, so the saved value is read from the NEW document only.
ab eval "window.__fmBeforeSave = true" >/dev/null 2>&1
ab find role button click --name "Save details" >/dev/null 2>&1
ab wait --fn "window.__fmBeforeSave === undefined && document.querySelector('input[name=display_name]')?.value === '$renamed'" --timeout 15000 >/dev/null 2>&1
check_url "saving returns to the editor" "*/creator/products/$SEED_DRAFT_ID/edit"
check_control "the editor shows the saved name" "textbox \"Display name\".*: $renamed"
ab_open "$SMOKE_BASE_URL/creator/products"
check_text "the list shows the renamed draft" "$renamed"
shot saved

# --- assets ----------------------------------------------------------------
ab_open "$SMOKE_BASE_URL/creator/assets"
check_text "the asset list renders" "Your assets"
check_text "the asset list shows the ready master" "Ready"
ab_open "$SMOKE_BASE_URL/creator/assets/upload"
check_text "the upload page renders" "Upload assets"
check_control "the upload page offers the session start" 'button "Start upload session"'
shot upload
no_page_errors "the creator journey raised no page errors"
