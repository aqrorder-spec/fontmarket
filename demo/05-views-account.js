/* ============================================================
   FontMarket demo — buyer account views.
   Mirrors app/Views/account/* (cart, checkout, orders, library,
   wishlists, profile) + storefront/payment/sandbox.
   ============================================================ */

function viewCart() {
  if (!isAuthed()) {
    return { admin: false, title: 'Cart', html: layoutPublic('Cart',
      '<div class="fm-empty" style="margin-top:18px"><p>Please sign in — cart is authenticated-only in this demo (CHK-005 policy: TBD by product owner).</p><p><a class="fm-btn" href="#/auth/login">Sign in</a></p></div>') };
  }
  var lines = cartLines();
  var t = computeTotals(lines, state.appliedCoupon);

  if (lines.length === 0) {
    return { admin: false, title: 'Your cart', html: layoutPublic('Your cart',
      flashHtml() + '<div class="fm-cart" style="margin-top:18px"><h1>Your cart</h1>' +
      '<p class="fm-muted">Your cart is empty.</p><p><a class="fm-btn" href="#/catalog/products">Browse fonts</a></p></div>') };
  }

  var items = lines.map(function (l, i) {
    var info = '<div class="fm-cart__item-info">' +
      '<span class="fm-cart__item-name"><a href="#/catalog/products/' + esc(l.slug) + '">' + esc(l.product ? l.product.display_name : l.slug) + '</a></span>' +
      '<span class="fm-cart__item-license fm-muted">' + esc(l.license_name) + '</span>' +
      (l.active ? '' : ' ' + badge('No longer available', 'warn')) + '</div>';
    var qtyForm = '<form class="fm-inline-form" onsubmit="return demoUpdateQty(event, ' + i + ')">' +
      '<label class="fm-muted" style="font-size:.8rem">Quantity</label>' +
      '<div style="display:flex;gap:6px"><input type="number" name="quantity" min="0" max="99" value="' + l.qty + '" style="width:70px;padding:7px 8px;border:1px solid var(--fm-line);border-radius:8px;font:inherit">' +
      '<button type="submit" class="fm-btn fm-btn--ghost fm-btn--small">Update</button></div></form>';
    var price = l.active
      ? '<span class="fm-cart__price">' + esc(money(l.unit_minor, 'USD')) + '<br><span class="fm-muted">(' + l.qty + ' ×)</span></span>'
      : '<span class="fm-cart__price fm-muted">Price unavailable</span>';
    var remove = '<form onsubmit="return demoRemoveLine(' + i + ')"><button type="submit" class="fm-btn fm-btn--ghost fm-btn--small">Remove</button></form>';
    return '<li class="fm-cart__item' + (l.active ? '' : ' fm-cart__item--inactive') + '">' + info + qtyForm + price + remove + '</li>';
  }).join('');

  var inner = flashHtml() + '<div class="fm-cart" style="margin-top:18px"><h1>Your cart</h1>' +
    (t.hasInactive ? '<div class="fm-flash fm-flash--error" role="alert">Some items in your cart are no longer available. Remove them to continue to checkout.</div>' : '') +
    '<ul class="fm-cart__items">' + items + '</ul>' +
    '<div class="fm-cart__subtotal"><strong>Subtotal</strong><span>' + esc(money(t.subtotal, 'USD')) + '</span></div>' +
    '<p class="fm-muted">' + lines.reduce(function (n, l) { return n + l.qty; }, 0) + ' item(s); taxes/checkout totals are computed at checkout.</p>' +
    '<div class="fm-actions" style="margin-top:14px">' +
      '<button type="button" class="fm-btn fm-btn--ghost" onclick="demoClearCart()">Clear cart</button>' +
      '<button type="button" class="fm-btn" ' + (t.hasInactive ? 'disabled' : '') + ' onclick="demoStartCheckout()">Proceed to checkout</button>' +
    '</div></div>';

  return { admin: false, title: 'Your cart', html: layoutPublic('Your cart', inner) };
}

/* ---- checkout (CHK-001..004, PAY-001) ---- */

function viewCheckout(ref) {
  if (!isAuthed()) return deniedView('checkout.execute');
  var cs = state.checkout;
  if (!cs || cs.ref !== ref) {
    return { admin: false, title: 'Checkout', html: layoutPublic('Checkout',
      '<p class="fm-muted" style="margin-top:18px">This checkout session could not be loaded.</p>' +
      '<p><a class="fm-btn" href="#/cart">Back to your cart</a></p>') };
  }

  var steps = '<div class="fm-steps"><span class="is-current">Cart</span><span class="is-current">Checkout</span><span>Pay</span><span>Library</span></div>';
  var t = cs.totals;

  var items = cs.lines.map(function (l) {
    return '<li class="fm-cart__item"><div class="fm-cart__item-info">' +
      '<span class="fm-cart__item-name"><a href="#/catalog/products/' + esc(l.slug) + '">' + esc(l.product ? l.product.display_name : l.slug) + '</a></span>' +
      '<span class="fm-cart__item-license fm-muted">' + esc(l.license_name) + '</span></div>' +
      '<span class="fm-cart__price">' + esc(money(l.unit_minor, 'USD')) + ' <span class="fm-muted">(' + l.qty + ' ×)</span></span><span></span></li>';
  }).join('');

  var couponRow = '<form class="fm-form" onsubmit="return demoApplyCoupon(event)" style="display:flex;gap:8px;align-items:end;max-width:420px">' +
    '<label style="flex:1">Coupon code<input name="code" placeholder="e.g. WELCOME10" value="' + esc(state.appliedCoupon ? state.appliedCoupon.code : '') + '"></label>' +
    '<button type="submit" class="fm-btn fm-btn--ghost">' + (state.appliedCoupon ? 'Applied ✓' : 'Apply') + '</button></form>' +
    (state.appliedCoupon ? '<p class="fm-muted">' + esc(state.appliedCoupon.code) + ' — ' + state.appliedCoupon.value + '% off. <a href="#" onclick="return demoRemoveCoupon()">Remove</a></p>' : '<p class="fm-muted">Try WELCOME10 (10%).</p>');

  var inner = flashHtml() + '<div class="fm-checkout" style="margin-top:18px"><h1>Checkout</h1>' + steps +
    '<p>Session <strong class="fm-mono">' + esc(cs.ref) + '</strong> ' + badge(cs.status, cs.status === 'initiated' ? 'warn' : 'ok') + '</p>' +
    '<p class="fm-muted">Totals below were computed "server-side" at initiation; the order you place snapshots price + license at confirmation (PAY-001). Idempotency key: <span class="fm-mono">' + esc(cs.idem) + '</span> (CHK-004 double-submit guard).</p>' +
    '<ul class="fm-checkout__items" style="margin-top:14px">' + items + '</ul>' +
    '<table class="fm-checkout__totals"><tbody>' +
      '<tr><th>Subtotal</th><td>' + esc(money(t.subtotal, 'USD')) + '</td></tr>' +
      '<tr><th>Discount</th><td>' + (t.discount ? '−' + esc(money(t.discount, 'USD')) : esc(money(0, 'USD'))) + (t.couponCode ? ' ' + badge(t.couponCode, 'ok') : '') + '</td></tr>' +
      '<tr><th>Platform fee</th><td>' + esc(money(t.fee, 'USD')) + (t.feePercent == null ? ' <span class="fm-muted">(fee OFF — DEC-010)</span>' : ' <span class="fm-muted">(' + t.feePercent + '%)</span>') + '</td></tr>' +
      '<tr><th>Tax</th><td>' + esc(money(t.tax, 'USD')) + ' <span class="fm-muted">(provider TBD)</span></td></tr>' +
      '<tr><th>Total (USD)</th><td><strong>' + esc(money(t.total, 'USD')) + '</strong></td></tr>' +
    '</tbody></table>' +
    '<h2 style="margin-top:22px">Coupon</h2>' + couponRow +
    '<h2 style="margin-top:22px">Payment method</h2>' +
    '<p>' + badge('fake', 'warn') + ' <span class="fm-muted">Sandbox provider (activePaymentProviders = ["fake"]; production provider decided by DEC-006 → PayPal, ADR-0021).</span></p>' +
    '<div class="fm-actions" style="margin-top:18px">' +
      '<button type="button" class="fm-btn" onclick="demoConfirmOrder()">Confirm and create order</button>' +
      '<button type="button" class="fm-btn fm-btn--ghost" onclick="demoAbandonCheckout()">Abandon session</button>' +
    '</div></div>';

  return { admin: false, title: 'Checkout', html: layoutPublic('Checkout', inner) };
}

/* ---- payment sandbox (storefront/payment/sandbox.php) ---- */

function viewPaymentSandbox(query) {
  var cs = state.checkout;
  var order = cs ? cs.order : null;
  var inner = '<section class="fm-payment-sandbox" style="margin-top:18px"><header><h1>Payment sandbox</h1>' +
    '<p class="fm-muted">SANDBOX page — fake-provider hosted-page stand-in; not a production payment surface.</p></header>' +
    (order
      ? '<div class="fm-panel"><h2>Order ' + esc(order.number) + '</h2>' +
        '<p>Amount: <strong>' + esc(money(order.total_minor, 'USD')) + '</strong></p>' +
        '<div class="fm-actions"><button type="button" class="fm-btn" onclick="demoPay(\'succeed\')">Simulate success</button>' +
        '<button type="button" class="fm-btn fm-btn--danger" onclick="demoPay(\'fail\')">Simulate failure</button></div>' +
        '<p class="fm-muted" style="margin-top:12px">The webhook handler verifies amount + currency against the order snapshot and is idempotent (PAY-003/004) — click "success" twice to see the guard hold.</p></div>'
      : '<div class="fm-empty"><p>No sandbox payment session. Open this page from a payment redirect link.</p></div>') +
    '</section>';
  return { admin: false, title: 'Payment sandbox', html: layoutPublic('Payment sandbox', inner) };
}

/* ---- orders ---- */

function viewOrders() {
  if (!isAuthed()) return deniedView('orders.self.read');
  var rows = state.orders.slice().reverse().map(function (o) {
    return '<tr><td><a href="#/account/orders/' + esc(o.number) + '"><strong class="fm-mono">' + esc(o.number) + '</strong></a></td>' +
      '<td>' + orderBadge(o.status) + '</td>' +
      '<td>' + esc(o.created_at) + '</td>' +
      '<td>' + o.items.length + '</td>' +
      '<td class="fm-money">' + esc(money(o.total_minor, o.currency)) + '</td></tr>';
  }).join('');
  var inner = flashHtml() + '<section style="margin-top:18px"><h1>Your orders</h1>' +
    (state.orders.length ? '<table class="fm-table"><thead><tr><th>Order</th><th>Status</th><th>Placed</th><th>Items</th><th>Total</th></tr></thead><tbody>' + rows + '</tbody></table>'
      : '<div class="fm-empty"><p>No orders yet.</p></div>') + '</section>';
  return { admin: false, title: 'Your orders', html: layoutPublic('Your orders', inner) };
}

function orderBadge(status) {
  var map = { paid: 'ok', completed: 'ok', fulfilled: 'ok', pending_payment: 'warn', payment_failed: 'bad', refunded: 'bad', cancelled: 'bad', expired: 'bad' };
  return badge(status, map[status] || '');
}

function viewOrderDetail(number) {
  if (!isAuthed()) return deniedView('orders.self.read');
  var o = null;
  state.orders.forEach(function (x) { if (x.number === number) o = x; });
  if (!o) return notFoundView();
  var items = o.items.map(function (it) {
    return '<tr><td><a href="#/catalog/products/' + esc(it.slug) + '">' + esc(it.display_name) + '</a></td>' +
      '<td>' + esc(it.license) + '</td><td>' + it.quantity + '</td>' +
      '<td class="fm-money">' + esc(money(it.unit_price_minor, o.currency)) + '</td>' +
      '<td class="fm-money">' + esc(money(it.unit_price_minor * it.quantity, o.currency)) + '</td></tr>';
  }).join('');
  var history = ['pending_payment'].concat(o.status === 'pending_payment' ? [] : [o.status]).map(function (s, i) {
    return '<li>' + esc(o.created_at) + ' — ' + s + '</li>';
  }).join('');
  var payBlock = o.status === 'pending_payment'
    ? '<div class="fm-actions"><button type="button" class="fm-btn" onclick="demoResumePay()">Continue to payment</button></div>'
    : '';
  var inner = flashHtml() + '<section style="margin-top:18px"><h1>Order ' + esc(o.number) + '</h1>' +
    '<p>' + orderBadge(o.status) + ' <span class="fm-muted">placed ' + esc(o.created_at) + '</span></p>' +
    '<table class="fm-table"><thead><tr><th>Product</th><th>License (snapshot)</th><th>Qty</th><th>Unit</th><th>Total</th></tr></thead><tbody>' + items + '</tbody></table>' +
    '<table class="fm-checkout__totals"><tbody>' +
      '<tr><th>Subtotal</th><td>' + esc(money(o.subtotal_minor, o.currency)) + '</td></tr>' +
      '<tr><th>Discount</th><td>' + esc(money(o.discount_minor, o.currency)) + '</td></tr>' +
      '<tr><th>Platform fee</th><td>' + esc(money(o.fee_minor, o.currency)) + '</td></tr>' +
      '<tr><th>Total</th><td><strong>' + esc(money(o.total_minor, o.currency)) + '</strong></td></tr>' +
    '</tbody></table>' +
    '<h2>History</h2><ul>' + history + '</ul>' + payBlock +
    '</section>';
  return { admin: false, title: o.number, html: layoutPublic(o.number, inner) };
}

/* ---- purchase library (LIC-004) + downloads (STR) ---- */

function viewLibrary() {
  if (!isAuthed()) return deniedView('entitlements.self.read');
  var rows = state.entitlements.map(function (e) {
    return '<tr><td><strong>' + esc(e.display_name) + '</strong><br><span class="fm-muted">' + esc(e.product_slug) + '</span></td>' +
      '<td class="fm-mono">' + esc(e.order_number) + '</td>' +
      '<td>' + esc(e.license) + '</td>' +
      '<td>' + badge(e.status, e.status === 'active' ? 'ok' : 'bad') + '</td>' +
      '<td>' + esc(e.granted_at) + '</td>' +
      '<td class="fm-actions"><a class="fm-btn fm-btn--ghost fm-btn--small" href="#/account/library/' + e.id + '">Details</a> ' +
      '<a class="fm-btn fm-btn--ghost fm-btn--small" href="#/account/library/' + e.id + '/receipt">Receipt</a> ' +
      (e.status === 'active' ? '<button type="button" class="fm-btn fm-btn--small" onclick="demoDownload(' + e.id + ')">Download</button>' : '') + '</td></tr>';
  }).join('');
  var inner = flashHtml() + '<section class="fm-library" style="margin-top:18px"><header><h1>Your purchase library</h1>' +
    '<p class="fm-muted">Licenses you purchased — their terms are frozen at purchase time.</p></header>' +
    (state.entitlements.length ? '<table class="fm-table"><thead><tr><th>Product</th><th>Order</th><th>License</th><th>Status</th><th>Granted</th><th>Actions</th></tr></thead><tbody>' + rows + '</tbody></table>'
      : '<div class="fm-empty"><p>No licenses yet — purchases you complete will appear here.</p></div>') +
    '<div data-fm-modal="grant-modal"><div class="fm-modal-box" id="grant-box"></div></div>' +
    '</section>';
  return { admin: false, title: 'Your purchase library', html: layoutPublic('Library', inner), after: function () {} };
}

function viewLibraryDetail(id) {
  if (!isAuthed()) return deniedView('entitlements.self.read');
  var e = null;
  state.entitlements.forEach(function (x) { if (x.id === id) e = x; });
  if (!e) return notFoundView();
  var p = productBySlug(e.product_slug);
  var terms = LICENSE_TEMPLATES.filter(function (t) { return t.name === e.license; })[0];
  var inner = flashHtml() + '<section style="margin-top:18px"><h1>' + esc(e.display_name) + ' — license details</h1>' +
    '<p><a href="#/account/library">← back to library</a></p>' +
    '<table class="fm-table"><tbody>' +
      '<tr><th>Entitlement</th><td class="fm-mono">#' + e.id + ' (' + badge(e.status, e.status === 'active' ? 'ok' : 'bad') + ')</td></tr>' +
      '<tr><th>Order</th><td class="fm-mono">' + esc(e.order_number) + '</td></tr>' +
      '<tr><th>License terms (frozen snapshot)</th><td>' + esc(terms ? terms.description : e.license) + '</td></tr>' +
      '<tr><th>Asset version</th><td class="fm-mono">' + esc(e.asset_version) + '</td></tr>' +
      '<tr><th>Granted at</th><td>' + esc(e.granted_at) + '</td></tr>' +
      '<tr><th>Downloads used</th><td>' + e.downloads_used + (state.settings.downloadAttemptLimit ? ' / ' + state.settings.downloadAttemptLimit : ' (uncapped — 0)') + '</td></tr>' +
    '</tbody></table>' +
    '<div class="fm-actions" style="margin-top:14px">' +
      (e.status === 'active' ? '<button type="button" class="fm-btn" onclick="demoDownload(' + e.id + ')">Download files</button>' : '') +
      '<a class="fm-btn fm-btn--ghost" href="#/account/library/' + e.id + '/receipt">View receipt</a>' +
    '</div></section>';
  return { admin: false, title: 'License details', html: layoutPublic('License details', inner) };
}

function viewReceipt(id) {
  if (!isAuthed()) return deniedView('entitlements.self.read');
  var e = null;
  state.entitlements.forEach(function (x) { if (x.id === id) e = x; });
  if (!e) return notFoundView();
  var o = null;
  state.orders.forEach(function (x) { if (x.number === e.order_number) o = x; });
  var it = o ? o.items.filter(function (x) { return x.slug === e.product_slug; })[0] : null;
  var inner = '<section style="margin-top:18px;max-width:640px"><h1>Receipt — ' + esc(e.display_name) + '</h1>' +
    '<div class="fm-panel"><p class="fm-muted">This document can be verified against order <span class="fm-mono">' + esc(e.order_number) + '</span> and the license terms version purchased (LIC-006).</p>' +
    '<table class="fm-table"><tbody>' +
      '<tr><th>Buyer</th><td>' + esc(actorEmail()) + '</td></tr>' +
      '<tr><th>Product</th><td>' + esc(e.display_name) + '</td></tr>' +
      '<tr><th>License</th><td>' + esc(e.license) + '</td></tr>' +
      '<tr><th>Amount paid</th><td class="fm-money">' + esc(money(it ? it.unit_price_minor * it.quantity : 0, 'USD')) + '</td></tr>' +
      '<tr><th>Order</th><td class="fm-mono">' + esc(e.order_number) + ' · paid ' + esc(o ? o.created_at : '') + '</td></tr>' +
      '<tr><th>Entitlement</th><td class="fm-mono">#' + e.id + ' · ' + esc(e.status) + '</td></tr>' +
    '</tbody></table>' +
    '<p class="fm-muted">Demo document — no tax/VAT lines (Tax module is post-MVP).</p></div></section>';
  return { admin: false, title: 'Receipt', html: layoutPublic('Receipt', inner) };
}

/* ---- wishlists ---- */

function viewWishlists() {
  if (!isAuthed()) return deniedView('entitlements.self.read');
  var lists = state.wishlists.map(function (w) {
    var items = w.items.map(function (slug) {
      var p = productBySlug(slug);
      var available = p && p.status === 'published';
      return '<li class="fm-card" style="display:flex;justify-content:space-between;gap:12px;align-items:center;padding:12px 16px;' + (available ? '' : 'opacity:.65') + '">' +
        '<div><strong>' + (p ? esc(p.display_name) : esc(slug)) + '</strong> ' + (available ? '' : badge('unavailable', 'warn')) + '<br><span class="fm-muted">' + esc(p ? p.foundry : '') + '</span></div>' +
        '<span class="fm-actions"><a class="fm-btn fm-btn--ghost fm-btn--small" href="#/catalog/products/' + esc(slug) + '">View</a>' +
        '<button type="button" class="fm-btn fm-btn--ghost fm-btn--small" onclick="demoWishlistRemove(' + w.id + ', \'' + esc(slug) + '\')">Remove</button></span></li>';
    }).join('');
    return '<section class="fm-panel"><h2>' + esc(w.name) + ' ' + badge(w.visibility) + '</h2>' +
      (w.items.length ? '<ul class="fm-wishlist-view__items">' + items + '</ul>' : '<p class="fm-muted">Empty list.</p>') + '</section>';
  }).join('');
  var inner = flashHtml() + '<section style="margin-top:18px"><h1>Your wishlists</h1>' +
    lists +
    '<h2>Create a wishlist</h2>' +
    '<form class="fm-form" onsubmit="return demoWishlistCreate(event)" style="max-width:420px">' +
    '<label>Name<input name="name" required maxlength="120"></label>' +
    '<button type="submit" class="fm-btn">Create</button></form></section>';
  return { admin: false, title: 'Wishlists', html: layoutPublic('Wishlists', inner) };
}

/* ---- profile ---- */

function viewProfile() {
  if (!isAuthed()) return deniedView('orders.self.read');
  var groups = groupsOf(state.persona).map(function (g) { return badge(g); }).join(' ');
  var inner = flashHtml() + '<section style="margin-top:18px;max-width:560px"><h1>Your account</h1>' +
    '<table class="fm-table"><tbody>' +
      '<tr><th>Email</th><td>' + esc(actorEmail()) + '</td></tr>' +
      '<tr><th>Groups (one account, many capabilities — PRD §3.1)</th><td>' + groups + '</td></tr>' +
      '<tr><th>Locale</th><td>en (id supported)</td></tr>' +
    '</tbody></table>' +
    '<h2>Profile</h2>' +
    '<form class="fm-form" onsubmit="return demoProfileSave(event)">' +
      '<label>Display name<input name="name" value="Nadia Readers"></label>' +
      '<label>Bio<textarea name="bio" maxlength="2000">Editor &amp; type enthusiast.</textarea></label>' +
      '<button type="submit" class="fm-btn">Save profile</button></form>' +
    '<p class="fm-muted" style="margin-top:10px">Bio max_length 2000, motivation reaches the reviewer, updated_at stamped via CAS write — the PM-RIDER-01 hardening.</p></section>';
  return { admin: false, title: 'Your account', html: layoutPublic('Account', inner) };
}
