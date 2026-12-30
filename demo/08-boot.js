/* ============================================================
   FontMarket demo — actions, route resolver, boot.
   All mutations mirror the real use-case sequencing: authorize →
   validate → mutate → audit → analytics → flash → render.
   ============================================================ */

/* ---------- cart & checkout actions (CHK, PAY, LIC, STR) ---------- */

function demoAddToCart(ev) {
  ev.preventDefault();
  var form = ev.target;
  var slug = form.product_slug.value;
  var optionId = parseInt(form.license_option_id.value, 10);
  var qty = Math.max(1, parseInt(form.quantity.value, 10) || 1);
  var p = productBySlug(slug);
  if (!p || p.status !== 'published') { setFlash('error', 'That product is not available.'); nav('#/catalog/products'); return false; }
  if (!isAuthed()) { setFlash('error', 'Please sign in first — checkout is authenticated-only in this demo.'); nav('#/auth/login'); return false; }
  var existing = null;
  state.cart.forEach(function (l) { if (l.slug === slug && l.optionId === optionId) existing = l; });
  if (existing) existing.qty += qty; else state.cart.push({ slug: slug, optionId: optionId, qty: qty });
  track('cart.item_added');
  audit('cart.item_added', p.display_name, 'license option #' + optionId + ' ×' + qty + ' — price re-resolved server-side');
  setFlash('ok', esc(p.display_name) + ' added to cart.');
  nav('#/cart');
  return false;
}

function demoUpdateQty(ev, i) {
  ev.preventDefault();
  var qty = parseInt(ev.target.quantity.value, 10);
  if (qty <= 0) { state.cart.splice(i, 1); setFlash('ok', 'Item removed.'); }
  else { state.cart[i].qty = qty; setFlash('ok', 'Quantity updated.'); }
  nav('#/cart'); return false;
}

function demoRemoveLine(i) {
  state.cart.splice(i, 1);
  setFlash('ok', 'Item removed.');
  render(); return false;
}

function demoClearCart() {
  state.cart = [];
  audit('cart.cleared', 'cart', '');
  setFlash('ok', 'Cart cleared.');
  render();
}

function demoStartCheckout() {
  var lines = cartLines();
  if (computeTotals(lines, state.appliedCoupon).hasInactive) { setFlash('error', 'Remove unavailable items first.'); nav('#/cart'); return; }
  var ref = 'FM-CS-' + String(Math.floor(Math.random() * 9000) + 1000);
  var idem = 'idem-' + Math.random().toString(36).slice(2, 10);
  state.checkout = {
    ref: ref, idem: idem, status: 'initiated',
    lines: lines, totals: computeTotals(lines, state.appliedCoupon),
    order: null
  };
  track('checkout.session_started');
  audit('checkout.session_started', ref, 'idempotency ' + idem);
  nav('#/checkout/' + ref);
}

function demoApplyCoupon(ev) {
  ev.preventDefault();
  var code = ev.target.code.value.trim().toUpperCase();
  if (!code) return false;
  var found = null;
  state.coupons.forEach(function (c) { if (c.code === code) found = c; });
  if (!found || !found.active) { setFlash('error', 'Unknown or inactive coupon code.'); render(); return false; }
  state.appliedCoupon = found;
  state.checkout.totals = computeTotals(state.checkout.lines, found);
  audit('checkout.coupon_applied', code, found.value + '% — slot reserved atomically (MKT)');
  setFlash('ok', 'Coupon ' + code + ' applied.');
  render(); return false;
}

function demoRemoveCoupon() {
  state.appliedCoupon = null;
  state.checkout.totals = computeTotals(state.checkout.lines, null);
  setFlash('ok', 'Coupon removed.');
  render(); return false;
}

function demoAbandonCheckout() {
  if (state.checkout) {
    state.checkout.status = 'abandoned';
    audit('checkout.session_abandoned', state.checkout.ref, '');
  }
  state.checkout = null;
  state.appliedCoupon = null;
  setFlash('ok', 'Checkout session abandoned.');
  nav('#/cart');
}

/* CHK-004: double-submit guard — the idempotency key means confirming
   twice creates ONE order. */
var lastConfirmIdem = null;

function demoConfirmOrder() {
  var cs = state.checkout;
  if (!cs) return;
  if (lastConfirmIdem === cs.idem) { setFlash('error', 'Duplicate submit blocked by idempotency key (CHK-004).'); render(); return; }
  lastConfirmIdem = cs.idem;

  state.orderSeq += 1;
  var order = {
    number: 'FM-2026-0' + state.orderSeq, status: 'pending_payment',
    created_at: new Date().toISOString().slice(0, 16).replace('T', ' '), currency: 'USD',
    items: cs.lines.filter(function (l) { return l.active; }).map(function (l) {
      return { slug: l.slug, display_name: l.product.display_name, license: l.license_name,
        unit_price_minor: l.unit_minor, quantity: l.qty };
    }),
    subtotal_minor: cs.totals.subtotal, discount_minor: cs.totals.discount,
    fee_minor: cs.totals.fee, tax_minor: cs.totals.tax, total_minor: cs.totals.total
  };
  state.orders.push(order);
  cs.status = 'confirmed';
  cs.order = order;
  audit('order.created', order.number, 'pending_payment · total ' + money(order.total_minor, 'USD') + ' · snapshots embedded (PAY-001)');
  setFlash('ok', 'Order ' + order.number + ' created — waiting for payment.');
  nav('#/payment/sandbox');
}

function demoPay(outcome) {
  var cs = state.checkout;
  if (!cs || !cs.order) return;

  if (outcome === 'fail') {
    cs.order.status = 'payment_failed';
    audit('payment.attempt_failed', cs.order.number, 'fake provider outcome=fail');
    setFlash('error', 'Payment failed — the order stays pending_payment; you can retry.');
    nav('#/account/orders/' + cs.order.number);
    return;
  }

  /* PAY-004 idempotent webhook: paying again must not double-issue */
  if (cs.order.status === 'paid') {
    setFlash('error', 'Webhook replay ignored — order already paid (idempotent handler, PAY-004).');
    nav('#/account/orders/' + cs.order.number);
    return;
  }

  var order = cs.order;
  order.status = 'paid';
  track('order.paid');

  /* Finance: append double-entry rows (commission = platformFeePercent of net) */
  var net = order.total_minor;
  var fee = order.fee_minor;
  var payableToCreator = net - fee;
  appendLedger('order.gross', order.number, 'Platform wallet', 'Buyer payment', net);
  appendLedger('order.commission', order.number, 'Platform revenue', 'Platform wallet', fee);
  appendLedger('order.payable', order.number, 'Creator payable', 'Platform wallet', payableToCreator);

  /* LIC-003: entitlement per order item after paid */
  order.items.forEach(function (it) {
    state.entitlementSeq += 1;
    state.entitlements.push({
      id: state.entitlementSeq, product_slug: it.slug, display_name: it.display_name,
      order_number: order.number, license: it.license, status: 'active',
      granted_at: new Date().toISOString().slice(0, 16).replace('T', ' '),
      downloads_used: 0, asset_version: 'v1'
    });
  });

  if (state.appliedCoupon) {
    state.appliedCoupon.redemptions += 1;
    state.appliedCoupon = null;
  }
  audit('payment.webhook_verified', order.number, 'succeeded · amount+currency matched snapshot · entitlements issued (LIC-003)');
  state.checkout = null;
  setFlash('ok', 'Payment verified server-side — entitlements issued to your library.');
  nav('#/account/library');
}

function demoResumePay() {
  if (!state.checkout) {
    /* rebuild a session from the pending order (demo simplification) */
    var pending = state.orders.filter(function (o) { return o.status === 'pending_payment'; })[0];
    if (!pending) { setFlash('error', 'No pending order.'); return; }
    var lines = pending.items.map(function (it) {
      var p = productBySlug(it.slug);
      var optId = (LICENSE_TEMPLATES.filter(function (t) { return t.name === it.license; })[0] || { id: 1 }).id;
      return { slug: it.slug, optionId: optId, qty: it.quantity, product: p, active: true, unit_minor: it.unit_price_minor, license_name: it.license };
    });
    state.checkout = { ref: 'FM-CS-' + String(Math.floor(Math.random() * 9000) + 1000), idem: 'idem-' + Math.random().toString(36).slice(2, 10), status: 'confirmed', lines: lines, order: pending,
      totals: { subtotal: pending.subtotal_minor, discount: pending.discount_minor, fee: pending.fee_minor, tax: pending.tax_minor, total: pending.total_minor, couponCode: null, feePercent: state.settings.platformFeePercent } };
  }
  nav('#/payment/sandbox');
}

function appendLedger(kind, orderNumber, debit, credit, amountMinor) {
  state.ledgerSeq += 1;
  state.ledger.push({ id: state.ledgerSeq, ts: new Date().toISOString().slice(0, 16).replace('T', ' '), currency: 'USD', kind: kind, order: orderNumber, debit: debit, credit: credit, amount_minor: amountMinor });
}

/* ---------- download grant (STR — one-time grant, TTL) ---------- */

function demoDownload(entId) {
  var e = null;
  state.entitlements.forEach(function (x) { if (x.id === entId) e = x; });
  if (!e || e.status !== 'active') return;
  if (state.settings.downloadAttemptLimit && e.downloads_used >= state.settings.downloadAttemptLimit) {
    setFlash('error', 'Download attempt limit reached (' + state.settings.downloadAttemptLimit + ').');
    render(); return;
  }
  e.downloads_used += 1;
  var ttl = state.settings.downloadUrlTtlSeconds;
  var grantRef = 'DG-' + Math.random().toString(36).slice(2, 8).toUpperCase();
  track('library.download_granted');
  audit('delivery.grant_issued', grantRef, 'entitlement #' + e.id + ' · TTL ' + ttl + 's · one-time stream');

  var box = document.getElementById('grant-box');
  var modal = document.querySelector('[data-fm-modal="grant-modal"]');
  if (box && modal) {
    box.innerHTML = '<h2>Your download is ready</h2>' +
      '<p class="fm-muted">One-time grant <span class="fm-mono">' + esc(grantRef) + '</span> for <strong>' + esc(e.display_name) + '</strong> (' + esc(e.license) + ', ' + esc(e.asset_version) + ').</p>' +
      '<p>The URL expires in <strong>' + ttl + ' seconds</strong> and is served through the entitlement check — never as a direct object URL (STR acceptance).</p>' +
      '<p class="fm-mono" style="border:1px dashed var(--fm-line);padding:10px;border-radius:8px;background:#fafafa">https://files.fontmarket.invalid/grants/' + esc(grantRef) + '/family.zip</p>' +
      '<div class="fm-actions"><button type="button" class="fm-btn" data-fm-close>Done</button></div>';
    modal.classList.add('is-open');
    var closer = modal.querySelector('[data-fm-close]');
    if (closer) closer.addEventListener('click', function () { modal.classList.remove('is-open'); });
    modal.addEventListener('click', function (ev) { if (ev.target === modal) modal.classList.remove('is-open'); });
  } else {
    setFlash('ok', 'Grant ' + grantRef + ' issued (TTL ' + ttl + 's).');
    nav('#/account/library');
  }
}

/* ---------- wishlist ---------- */

function demoAddToWishlist(ev, slug) {
  ev.preventDefault();
  var wid = parseInt(ev.target.wishlist_id.value, 10);
  var w = null;
  state.wishlists.forEach(function (x) { if (x.id === wid) w = x; });
  if (!w) return false;
  if (w.items.indexOf(slug) === -1) {
    w.items.push(slug);
    track('wishlist.item_added');
    audit('wishlist.item_added', w.name, slug);
    setFlash('ok', 'Saved to ' + w.name + '.');
  } else setFlash('ok', 'Already in ' + w.name + '.');
  render(); return false;
}

function demoWishlistRemove(wid, slug) {
  state.wishlists.forEach(function (w) {
    if (w.id === wid) w.items = w.items.filter(function (s) { return s !== slug; });
  });
  audit('wishlist.item_removed', slug, 'wishlist #' + wid);
  setFlash('ok', 'Removed from wishlist.');
  render();
}

function demoWishlistCreate(ev) {
  ev.preventDefault();
  var name = ev.target.name.value.trim();
  if (!name) return false;
  var id = state.wishlists.reduce(function (m, w) { return Math.max(m, w.id); }, 0) + 1;
  state.wishlists.push({ id: id, name: name, visibility: 'private', items: [] });
  audit('wishlist.created', name, '');
  setFlash('ok', 'Wishlist created.');
  render(); return false;
}

/* ---------- creator actions ---------- */

function demoApplyCreator(ev) {
  ev.preventDefault();
  var store = ev.target.store_name.value.trim();
  var motivation = ev.target.motivation.value.trim();
  if (!store || !motivation) return false;
  var id = state.creatorApps.reduce(function (m, a) { return Math.max(m, a.id); }, 0) + 1;
  state.creatorApps.push({ id: id, user_email: actorEmail(), store_name: store, motivation: motivation, status: 'pending', submitted_at: new Date().toISOString().slice(0, 16).replace('T', ' ') });
  audit('creator.application_submitted', store, 'serialized per user_id (CRT-002)');
  setFlash('ok', 'Application submitted — a moderator will review it (switch to Moderator or Admin to decide).');
  nav('#/creator/apply');
  return false;
}

function demoStoreSave(ev) {
  ev.preventDefault();
  audit('creator.store_updated', ev.target.name.value, 'atomic txn + audit boundary (CRE-03)');
  setFlash('ok', 'Store profile saved.');
  render(); return false;
}

function demoPayoutProfileSave(ev) {
  ev.preventDefault();
  audit('creator.payout_profile_saved', 'Ghost Foundry', 'ciphertext AAD user|column bound (CRE-04b), re-auth verified (CRE-04c)');
  setFlash('ok', 'Payout profile saved (encrypted at rest).');
  render(); return false;
}

function demoProductCreate(ev) {
  ev.preventDefault();
  var f = ev.target;
  var family = f.family.value.trim();
  if (!family) return false;
  var slugBase = family.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '');
  var id = state.products.reduce(function (m, p) { return Math.max(m, p.id); }, 100) + 1;
  state.products.push({
    id: id, slug: slugBase, display_name: family, family_name: family.split(' ')[0],
    foundry: 'Ghost Foundry', creator_slug: 'ghost-foundry', category: f.category.value,
    classification: 'serif', tags: [], status: 'draft', version: 1,
    updated_at: new Date().toISOString().slice(0, 16).replace('T', ' '),
    price_minor: parseInt(f.price.value, 10) || 4900, currency: 'USD',
    short_description: f.short.value, full_description: f.short.value,
    design_story: '', usage_notes: '', styles: styles(['Regular']),
    metadata: { classification: 'serif', supported_languages: ['English'], supported_scripts: ['Latin'], opentype_features: ['kern'], variable_axes: [], metadata_source: 'creator_input' },
    published_at: null, rating: 0, review_count: 0, sales: 0
  });
  audit('catalog.product.draft_saved', family + ' #' + id, 'v1 created (CAT-001)');
  setFlash('ok', 'Draft saved — it is not public until moderation approves (CAT-007).');
  render(); return false;
}

function demoProductSubmit(id) {
  var p = productById(id);
  if (!p) return;
  p.status = 'submitted';
  p.updated_at = new Date().toISOString().slice(0, 16).replace('T', ' ');
  audit('catalog.product.submitted', p.display_name + ' #' + p.id, 'entered moderation queue');
  setFlash('ok', p.display_name + ' submitted for moderation.');
  render();
}

function demoProductPublish(id) {
  var p = productById(id);
  if (!p) return;
  p.status = 'published';
  p.published_at = new Date().toISOString().slice(0, 10);
  p.updated_at = p.published_at;
  audit('catalog.product.published', p.display_name + ' #' + p.id, 'cache invalidated (CAT-001)');
  setFlash('ok', p.display_name + ' is now live in the storefront.');
  render();
}

function demoProductArchive(id) {
  var p = productById(id);
  if (!p) return;
  p.status = 'archived';
  p.updated_at = new Date().toISOString().slice(0, 16).replace('T', ' ');
  audit('catalog.product.archived', p.display_name + ' #' + p.id, '');
  setFlash('ok', p.display_name + ' archived.');
  render();
}

function demoAssetUpload(ev) {
  ev.preventDefault();
  var p = productById(parseInt(ev.target.product.value, 10));
  if (!p) return false;
  p.version += 1;
  p.updated_at = new Date().toISOString().slice(0, 16).replace('T', ' ');
  audit('asset.upload_completed', p.display_name, 'v' + p.version + ' · scan passed · private-master');
  setFlash('ok', 'Uploaded & scanned (simulated): v' + p.version + ' ready.');
  render(); return false;
}

function demoRequestPayout(ev) {
  ev.preventDefault();
  var amount = ev.target.amount.value.trim();
  var currency = ev.target.currency.value;
  var minor = Math.round(parseFloat(amount || '0') * 100);
  if (!minor || minor <= 0) { setFlash('error', 'Enter an amount above zero.'); render(); return false; }
  var id = state.payouts.reduce(function (m, x) { return Math.max(m, x.id); }, 0) + 1;
  state.payouts.push({ id: id, creator: 'Ghost Foundry', amount_minor: minor, currency: currency, status: 'pending', requested_at: new Date().toISOString().slice(0, 16).replace('T', ' ') });
  audit('finance.payout.requested', 'Payout #' + id, currency + ' ' + amount);
  setFlash('ok', 'Payout requested — Finance can approve it (switch persona to Finance).');
  render(); return false;
}

/* ---------- moderation & admin actions ---------- */

function demoModeration(id, action) {
  var p = productById(id);
  if (!p) return;
  if (!can(PERMISSIONS.moderationDecide)) { setFlash('error', 'Permission denied — moderation.products.decide required.'); render(); return; }
  var now = new Date().toISOString().slice(0, 16).replace('T', ' ');
  switch (action) {
    case 'pickup':
      p.status = 'under_review'; break;
    case 'approve':
      p.status = 'approved'; break;
    case 'reject':
      p.status = 'rejected'; break;
    case 'request-changes':
      p.status = 'changes_requested'; break;
    case 'suspend':
      p.status = 'suspended'; break;
  }
  p.updated_at = now;
  audit('moderation.product.' + action, p.display_name + ' #' + p.id, 'actor + reason + product version recorded (CAT-007)');
  setFlash('ok', 'Decision recorded: ' + p.display_name + ' → ' + (PRODUCT_STATUS_LABELS[p.status] || p.status) + '.');
  render();
}

function demoCreatorApp(id, decision) {
  if (!can(PERMISSIONS.creatorAppsDecide)) { setFlash('error', 'Permission denied — creator.applications.decide required.'); render(); return; }
  var a = null;
  state.creatorApps.forEach(function (x) { if (x.id === id) a = x; });
  if (!a) return;
  a.status = decision === 'approve' ? 'approved' : 'rejected';
  audit('creator.application_' + a.status, a.store_name, 'row locked FOR UPDATE → profile + outbox + audit atomic (CRT-001)');
  setFlash('ok', a.store_name + ' ' + a.status + '.' + (decision === 'approve' ? ' Store provisioned.' : ''));
  render();
}

function demoCouponToggle(id) {
  if (!can(PERMISSIONS.couponsManage)) { setFlash('error', 'Permission denied.'); render(); return; }
  state.coupons.forEach(function (c) { if (c.id === id) c.active = !c.active; });
  audit('promotion.coupon_toggled', 'coupon #' + id, '');
  setFlash('ok', 'Coupon updated.');
  render();
}

function demoCouponCreate(ev) {
  ev.preventDefault();
  var code = ev.target.code.value.trim().toUpperCase();
  var value = parseInt(ev.target.value.value, 10);
  if (!code || !value) return false;
  var id = state.coupons.reduce(function (m, c) { return Math.max(m, c.id); }, 0) + 1;
  state.coupons.push({ id: id, code: code, kind: 'percent', value: value, max_redemptions: 100, redemptions: 0, active: true, expires_at: '2027-06-30' });
  audit('promotion.coupon_created', code, value + '%');
  setFlash('ok', 'Coupon ' + code + ' created — buyers can apply it at checkout.');
  render(); return false;
}

function demoPayoutApprove(id) {
  if (!can(PERMISSIONS.financePayoutsApprove)) { setFlash('error', 'Permission denied — finance.payouts.approve required.'); render(); return; }
  state.payouts.forEach(function (p) {
    if (p.id === id) { p.status = 'processed'; p.processed_at = new Date().toISOString().slice(0, 16).replace('T', ' '); }
  });
  audit('finance.payout.processed', 'Payout #' + id, 'ledger adjusted; real bank payout = production gap');
  setFlash('ok', 'Payout #' + id + ' processed.');
  render();
}

function demoReviewHide(id) {
  if (!can(PERMISSIONS.reviewsModerate)) { setFlash('error', 'Permission denied.'); render(); return; }
  Object.keys(REVIEWS).forEach(function (slug) {
    REVIEWS[slug].forEach(function (r) { if (r.id === id) r.status = 'suspended'; });
  });
  audit('engagement.review.suspended', 'review #' + id, '');
  setFlash('ok', 'Review suspended.');
  render();
}

function demoSettingsSave(ev) {
  ev.preventDefault();
  if (!can(PERMISSIONS.settingsManage)) { setFlash('error', 'Permission denied.'); render(); return false; }
  var f = ev.target;
  var s = state.settings;
  var changes = [];
  if (f.siteName.value.trim() && f.siteName.value.trim() !== s.siteName) { s.siteName = f.siteName.value.trim(); changes.push('siteName'); }
  var feeRaw = f.platformFeePercent.value.trim();
  var feeNew = feeRaw === '' ? null : parseFloat(feeRaw);
  if (feeNew !== s.platformFeePercent) { s.platformFeePercent = feeNew; changes.push('platformFeePercent' + (feeNew == null ? ' → OFF' : ' → ' + feeNew + '%')); }
  var dl = parseInt(f.downloadAttemptLimit.value, 10) || 0;
  if (dl !== s.downloadAttemptLimit) { s.downloadAttemptLimit = dl; changes.push('downloadAttemptLimit'); }
  var ttl = Math.min(3600, Math.max(30, parseInt(f.downloadUrlTtlSeconds.value, 10) || 300));
  if (ttl !== s.downloadUrlTtlSeconds) { s.downloadUrlTtlSeconds = ttl; changes.push('downloadUrlTtlSeconds'); }
  if (f.defaultCurrency.value !== s.defaultCurrency) { s.defaultCurrency = f.defaultCurrency.value; changes.push('defaultCurrency'); }
  var mm = f.maintenanceMode.checked;
  if (mm !== s.maintenanceMode) { s.maintenanceMode = mm; changes.push('maintenanceMode ' + (mm ? 'ON — storefront offline' : 'OFF')); }
  audit('settings.updated', 'Marketplace.*', changes.length ? changes.join(', ') : 'no effective change');
  setFlash('ok', 'Settings saved.' + (changes.length ? ' Changed: ' + changes.join(', ') + '.' : ' Nothing changed.') + ' Audit row written.');
  render(); return false;
}

function demoProfileSave(ev) {
  ev.preventDefault();
  audit('identity.profile_updated', actorEmail(), 'CAS write stamped updated_at · bio ≤ 2000');
  setFlash('ok', 'Profile saved.');
  render(); return false;
}

function demoSearch(ev) {
  ev.preventDefault();
  var f = ev.target;
  var parts = [];
  if (f.q.value.trim()) parts.push('q=' + encodeURIComponent(f.q.value.trim()));
  if (f.classification.value) parts.push('classification=' + encodeURIComponent(f.classification.value));
  if (f.price_min.value) parts.push('price_min=' + encodeURIComponent(f.price_min.value));
  if (f.price_max.value) parts.push('price_max=' + encodeURIComponent(f.price_max.value));
  parts.push('sort=' + encodeURIComponent(f.sort.value));
  nav('#/search' + (parts.length ? '?' + parts.join('&') : ''));
  return false;
}

function demoAuthNotice(ev) {
  ev.preventDefault();
  setFlash('ok', 'Demo only — authentication is simulated via the persona switcher in the top banner.');
  render();
  return false;
}

/* ---------- route resolver (explicit routes only) ---------- */

function resolve(seg, query) {
  /* maintenance mode: storefront offline for visitors (admin stays up) */
  var isAdminRoute = seg[0] === 'admin';
  if (state.settings.maintenanceMode && !isAdminRoute && seg[0] !== 'about') return viewMaintenance();

  if (seg.length === 0) return viewCatalog(query);
  switch (seg[0]) {
    case 'catalog':
      if (seg[1] === 'products') {
        if (seg[2] === undefined) return viewCatalog(query);
        if (seg[3] === 'reviews') return viewProductReviews(seg[2]);
        return viewProductDetail(seg[2]);
      }
      if (seg[1] === 'categories') return viewCategories();
      if (seg[1] === 'collections') return seg[2] ? viewCollectionDetail(seg[2]) : viewCollections();
      break;
    case 'search': return viewSearch(query);
    case 'creators': return viewCreatorStore(seg[1]);
    case 'auth': return viewAuth(seg[1] || 'login');
    case 'login': return viewAuth('login');
    case 'cart': return viewCart();
    case 'checkout': return viewCheckout(seg[1]);
    case 'payment': return seg[1] === 'sandbox' ? viewPaymentSandbox(query) : notFoundView();
    case 'account':
      if (seg[1] === 'orders') return seg[2] ? viewOrderDetail(seg[2]) : viewOrders();
      if (seg[1] === 'library') {
        if (seg[2] === undefined) return viewLibrary();
        if (seg[3] === 'receipt') return viewReceipt(parseInt(seg[2], 10));
        return viewLibraryDetail(parseInt(seg[2], 10));
      }
      if (seg[1] === 'wishlists') return viewWishlists();
      return viewProfile();
    case 'creator':
      if (seg[1] === 'apply') return viewCreatorApply();
      if (seg[1] === 'store') return viewCreatorStore();
      if (seg[1] === 'products') return viewCreatorProducts();
      if (seg[1] === 'assets') return viewCreatorAssets();
      if (seg[1] === 'sales') return viewCreatorSales();
      if (seg[1] === 'payout') return viewCreatorPayoutProfile();
      break;
    case 'admin':
      if (seg[1] === undefined) return viewAdminDashboard();
      if (seg[1] === 'moderation' && seg[2] === 'products') return viewModeration();
      if (seg[1] === 'catalog') {
        if (seg[2] === 'taxonomy') return viewTaxonomy();
        if (seg[2] === 'collections') return viewAdminCollections();
      }
      if (seg[1] === 'creators' && seg[2] === 'applications') return viewCreatorApps();
      if (seg[1] === 'promotions' && seg[2] === 'coupons') return viewCoupons();
      if (seg[1] === 'finance') {
        if (seg[2] === 'payouts') return viewPayouts();
        if (seg[2] === 'reconciliation') return viewReconciliation();
        return viewFinance();
      }
      if (seg[1] === 'audit') return viewAudit();
      if (seg[1] === 'users') return viewUsers();
      if (seg[1] === 'analytics') return viewAnalytics();
      if (seg[1] === 'settings') return viewSettings();
      if (seg[1] === 'licenses') return viewLicenses();
      if (seg[1] === 'notifications') return viewNotifications();
      if (seg[1] === 'reviews') return viewAdminReviews();
      break;
    case 'about': return viewAbout();
  }
  return notFoundView();
}

/* ---------- specimen (port of resources/js/specimen.js — CAT-005 + §6.12 beacon) ---------- */

function initSpecimen() {
  var root = document.querySelector('[data-fm-specimen]');
  if (!root) return;
  var preview = root.querySelector('[data-fm-specimen-preview]');
  if (!preview) return;
  var input = root.querySelector('[data-fm-specimen-text]');
  var size = root.querySelector('[data-fm-specimen-size]');
  var lineHeight = root.querySelector('[data-fm-specimen-leading]');
  var align = root.querySelector('[data-fm-specimen-align]');
  var sent = {};

  function beacon(kind) {
    if (sent[kind]) return;
    sent[kind] = true;
    track('catalog.specimen_interacted'); /* fire-and-forget in the real app */
  }
  if (input) input.addEventListener('input', function () {
    preview.textContent = input.value || preview.dataset.initial || '';
    beacon('text');
  });
  if (size) size.addEventListener('input', function () {
    preview.style.fontSize = size.value + 'px';
    var label = root.querySelector('[data-fm-specimen-size-value]');
    if (label) label.textContent = size.value + 'px';
    beacon('size');
  });
  if (lineHeight) lineHeight.addEventListener('input', function () {
    preview.style.lineHeight = lineHeight.value;
    beacon('line_height');
  });
  if (align) align.addEventListener('change', function () {
    preview.style.textAlign = align.value;
    beacon('align');
  });
}

/* ---------- demo banner + boot ---------- */

function renderBanner() {
  var el = document.getElementById('fm-demo-banner');
  if (!el) return;
  var personaBtns = Object.keys(PERSONAS).map(function (key) {
    var p = PERSONAS[key];
    return '<button type="button" data-persona="' + key + '" aria-pressed="' + (state.persona === key) + '" title="' + esc(p.label + ' — groups: ' + (p.groups.join(', ') || 'none')) + '">' + esc(p.label) + '</button>';
  }).join('');
  el.innerHTML = '<div class="fm-container">' +
    '<span><strong>DEMO</strong> — static replica of the FontMarket marketplace. Data is invented; state resets on reload. <a href="#/about" style="color:#ffd7a8">About this demo →</a></span>' +
    '<span class="fm-demo-personas" role="group" aria-label="Demo persona switcher">' + personaBtns +
    '<button type="button" data-persona="reset" title="Reset all demo state to seed">↺ Reset</button></span>' +
    '</div>';
  el.querySelectorAll('[data-persona]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var key = btn.getAttribute('data-persona');
      if (key === 'reset') { resetDemo(); renderBanner(); render(); return; }
      state.persona = key;
      audit('demo.persona_switched', PERSONAS[key].label, 'groups: ' + (PERSONAS[key].groups.join(', ') || 'none'));
      renderBanner();
      /* re-resolve current route under new permissions */
      render();
    });
  });
}

document.addEventListener('click', function (ev) {
  var signout = ev.target.closest ? ev.target.closest('[data-act="signout"]') : null;
  if (signout) {
    state.persona = 'visitor';
    renderBanner();
    setFlash('ok', 'Signed out (demo).');
    nav('#/');
    render();
  }
});

function boot() {
  appEl = document.getElementById('fm-app');
  renderBanner();
  window.addEventListener('hashchange', render);
  if (!window.location.hash) window.location.hash = '#/';
  render();
}

boot();
