/* ============================================================
   FontMarket demo — core: state, helpers, router.
   Mirrors repo contracts: esc() everywhere (anti-XSS), money as
   INT minor units formatted via money(x/100) (ADR-0010), explicit
   routes only (auto-route OFF), deny-by-default authorization.
   ============================================================ */

/* ---------- helpers ---------- */

function esc(s) {
  return String(s == null ? '' : s)
    .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;').replace(/'/g, '&#039;');
}

function money(minor, currency) {
  var cur = currency || 'USD';
  return cur + ' ' + Number(minor / 100).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

function productBySlug(slug) {
  for (var i = 0; i < state.products.length; i++) if (state.products[i].slug === slug) return state.products[i];
  return null;
}
function productById(id) {
  for (var i = 0; i < state.products.length; i++) if (state.products[i].id === id) return state.products[i];
  return null;
}
function publishedProducts() {
  return state.products.filter(function (p) { return p.status === 'published'; });
}
function licenseOptions(p) {
  return LICENSE_TEMPLATES.map(function (t) {
    return { id: t.id, template_id: t.id, name: t.name, description: t.description,
      price_minor: Math.round(p.price_minor * t.multiplier), is_default: t.id === 1 };
  });
}
function optionPrice(p, optionId) {
  var opts = licenseOptions(p);
  for (var i = 0; i < opts.length; i++) if (opts[i].id === optionId) return opts[i].price_minor;
  return p.price_minor;
}

/* esc() is applied at BUILD time for trusted labels; every dynamic
   string passes through esc() — same discipline as the PHP views. */
function badge(text, kind) {
  return '<span class="fm-badge' + (kind ? ' fm-badge--' + kind : '') + '">' + esc(text) + '</span>';
}

function stars(rating) {
  var full = Math.round(rating);
  var out = '';
  for (var i = 0; i < 5; i++) out += (i < full ? '★' : '☆');
  return '<span class="fm-stars" aria-label="' + rating + ' of 5">' + out + '</span>';
}

/* ---------- state ---------- */

var state = {
  persona: 'buyer',
  products: PRODUCTS.slice(),
  cart: [],
  orders: JSON.parse(JSON.stringify(SEEDED_ORDERS)),
  entitlements: JSON.parse(JSON.stringify(SEEDED_ENTITLEMENTS)),
  ledger: JSON.parse(JSON.stringify(SEEDED_LEDGER)),
  coupons: JSON.parse(JSON.stringify(SEEDED_COUPONS)),
  creatorApps: JSON.parse(JSON.stringify(SEEDED_CREATOR_APPS)),
  payouts: JSON.parse(JSON.stringify(SEEDED_PAYOUTS)),
  users: JSON.parse(JSON.stringify(SEEDED_USERS)),
  audit: JSON.parse(JSON.stringify(SEEDED_AUDIT)),
  analytics: JSON.parse(JSON.stringify(SEEDED_ANALYTICS)),
  wishlists: JSON.parse(JSON.stringify(SEEDED_WISHLISTS)),
  settings: JSON.parse(JSON.stringify(SETTINGS)),
  checkout: null,          /* current checkout session (one at a time in the demo) */
  appliedCoupon: null,
  flash: null,             /* { kind: 'ok'|'error', text } */
  orderSeq: 352,
  ledgerSeq: 4,
  auditSeq: 4,
  entitlementSeq: 503,
  grantTtl: null           /* last one-time download grant */
};

function resetDemo() {
  state.products = PRODUCTS.slice();
  state.cart = [];
  state.orders = JSON.parse(JSON.stringify(SEEDED_ORDERS));
  state.entitlements = JSON.parse(JSON.stringify(SEEDED_ENTITLEMENTS));
  state.ledger = JSON.parse(JSON.stringify(SEEDED_LEDGER));
  state.coupons = JSON.parse(JSON.stringify(SEEDED_COUPONS));
  state.creatorApps = JSON.parse(JSON.stringify(SEEDED_CREATOR_APPS));
  state.payouts = JSON.parse(JSON.stringify(SEEDED_PAYOUTS));
  state.users = JSON.parse(JSON.stringify(SEEDED_USERS));
  state.audit = JSON.parse(JSON.stringify(SEEDED_AUDIT));
  state.analytics = JSON.parse(JSON.stringify(SEEDED_ANALYTICS));
  state.wishlists = JSON.parse(JSON.stringify(SEEDED_WISHLISTS));
  state.settings = JSON.parse(JSON.stringify(SETTINGS));
  state.checkout = null;
  state.appliedCoupon = null;
  state.flash = { kind: 'ok', text: 'Demo state reset to seed.' };
}

/* ---------- authorization (deny by default; PRD §3.2) ---------- */

function groupsOf(persona) {
  return (PERSONAS[persona] || PERSONAS.visitor).groups;
}
function can(permission) {
  var g = groupsOf(state.persona);
  for (var i = 0; i < g.length; i++) {
    var perms = GROUPS[g[i]] || [];
    if (perms.indexOf('*') !== -1 || perms.indexOf(permission) !== -1) return true;
  }
  return false;
}
function isAuthed() { return state.persona !== 'visitor'; }

function actorEmail() {
  switch (state.persona) {
    case 'visitor': return 'visitor (anonymous)';
    case 'buyer': return 'nadia@readers.demo';
    case 'creator': return 'hello@ghostfoundry.demo';
    case 'moderator': return 'mod@fontmarket.demo';
    case 'finance': return 'finance@fontmarket.demo';
    case 'admin': return 'admin@fontmarket.demo';
  }
  return 'unknown';
}

/* ---------- audit + analytics (Admin & Audit module, §6.12) ---------- */

function audit(action, target, detail) {
  state.auditSeq += 1;
  state.audit.unshift({
    id: state.auditSeq,
    ts: new Date().toISOString().slice(0, 16).replace('T', ' '),
    actor: actorEmail(),
    action: action,
    target: target,
    detail: detail || ''
  });
}

function track(eventName) {
  if (!state.analytics.events[eventName]) state.analytics.events[eventName] = 0;
  state.analytics.events[eventName] += 1;
}

/* ---------- flash ---------- */

function setFlash(kind, text) { state.flash = { kind: kind, text: text }; }
function takeFlash() {
  var f = state.flash; state.flash = null; return f;
}
function flashHtml() {
  var f = takeFlash();
  if (!f) return '';
  return '<div class="fm-flash fm-flash--' + (f.kind === 'ok' ? 'ok' : 'error') + '" role="' + (f.kind === 'ok' ? 'status' : 'alert') + '">' + esc(f.text) + '</div>';
}

/* ---------- pricing engine ("server-side" CHK-002) ---------- */

function cartLines() {
  return state.cart.map(function (line) {
    var p = productBySlug(line.slug);
    var active = !!(p && p.status === 'published');
    var unit = active ? optionPrice(p, line.optionId) : null;
    return { slug: line.slug, optionId: line.optionId, qty: line.qty, product: p,
      active: active, unit_minor: unit, license_name: (LICENSE_TEMPLATES.filter(function (t) { return t.id === line.optionId; })[0] || {}).name || '—' };
  });
}

function computeTotals(lines, coupon) {
  var subtotal = 0, hasInactive = false;
  lines.forEach(function (l) {
    if (l.active) subtotal += l.unit_minor * l.qty; else hasInactive = true;
  });
  var discount = 0, couponCode = null;
  if (coupon && subtotal > 0) {
    discount = Math.round(subtotal * coupon.value / 100);
    couponCode = coupon.code;
  }
  var feePercent = state.settings.platformFeePercent;
  var fee = (feePercent == null) ? 0 : Math.round((subtotal - discount) * feePercent / 100);
  var tax = 0; /* tax provider integration TBD — DEC register (Tax module post-MVP) */
  var total = subtotal - discount + fee + tax;
  return { subtotal: subtotal, discount: discount, fee: fee, tax: tax, total: total,
    hasInactive: hasInactive, couponCode: couponCode, feePercent: feePercent };
}

/* ---------- router (explicit routes only — PRD §9.4/§11.2) ---------- */

var appEl = null;

function nav(hash) { window.location.hash = hash; }

function render() {
  if (!appEl) return;
  var raw = window.location.hash.replace(/^#/, '') || '/';
  var path = raw.split('?')[0];
  var query = {};
  raw.split('?')[1] && raw.split('?')[1].split('&').forEach(function (kv) {
    var pair = kv.split('=');
    query[decodeURIComponent(pair[0] || '')] = decodeURIComponent((pair[1] || '').replace(/\+/g, ' '));
  });
  var seg = path.split('/').filter(Boolean);

  var view = resolve(seg, query);
  appEl.innerHTML = view.html;
  document.title = view.title + ' — ' + esc(state.settings.siteName) + (view.admin ? ' admin' : '');
  document.body.className = view.admin ? 'fm-admin' : '';
  window.scrollTo(0, 0);
  if (view.after) view.after();
}

function layoutPublic(title, inner, opts) {
  opts = opts || {};
  var userArea;
  if (isAuthed()) {
    userArea = '<span class="fm-muted">' + esc(actorEmail()) + '</span>' +
      '<button type="button" class="fm-btn fm-btn--ghost fm-btn--small" data-act="signout">Sign out</button>';
  } else {
    userArea = '<a class="fm-btn fm-btn--ghost fm-btn--small" href="#/auth/login">Sign in</a>';
  }
  var cartCount = state.cart.reduce(function (n, l) { return n + l.qty; }, 0);
  var extra = '';
  if (state.persona === 'creator' || state.persona === 'admin') {
    extra += '<a href="#/creator/products">Creator</a><a href="#/creator/sales">Sales</a>';
  }
  return '' +
  '<header class="fm-header"><div class="container fm-container">' +
    '<a class="fm-logo" href="#/">' + esc(state.settings.siteName) + '</a>' +
    '<nav class="fm-nav" aria-label="Primary">' +
      '<a href="#/catalog/products">Browse</a>' +
      '<a href="#/catalog/collections">Collections</a>' +
      '<a href="#/catalog/categories">Categories</a>' +
      '<a href="#/search">Search</a>' +
      (isAuthed() ? '<a href="#/account/library">Library</a>' : '') +
      extra +
      '<a href="#/cart">Cart' + (cartCount ? ' (' + cartCount + ')' : '') + '</a>' +
      (isAuthed() ? '<a href="#/account">Account</a>' : '') +
      '<a href="#/about">About</a>' +
    '</nav>' +
    userArea +
  '</div></header>' +
  '<main class="fm-container">' + inner + '</main>' +
  '<footer class="fm-footer"><div class="fm-container">' +
    '<span>© 2026 ' + esc(state.settings.siteName) + ' — demo replica. License terms TBD (DEC-001/DEC-013). ' +
    'Not the real marketplace: <a href="https://github.com/aqrorder-spec/fontmarket" target="_blank" rel="noopener">source repository</a>.</span>' +
  '</div></footer>';
}

function layoutAdmin(title, inner, active) {
  function on(x) { return x === active ? ' style="font-weight:600;color:#1c232e"' : ''; }
  var userArea = isAuthed() ? '<span class="fm-muted">' + esc(actorEmail()) + '</span>' : '';
  return '' +
  '<header class="fm-admin__header"><div class="fm-container">' +
    '<a class="fm-logo" href="#/admin">' + esc(state.settings.siteName) + ' admin</a>' +
    '<nav class="fm-admin__nav" aria-label="Admin">' +
      '<a href="#/admin/moderation/products"' + on('moderation') + '>Moderation</a>' +
      '<a href="#/admin/creators/applications"' + on('creatorapps') + '>Creator applications</a>' +
      '<a href="#/admin/promotions/coupons"' + on('coupons') + '>Coupons</a>' +
      '<a href="#/admin/finance"' + on('finance') + '>Finance</a>' +
      '<a href="#/admin/analytics"' + on('analytics') + '>Analytics</a>' +
      '<a href="#/admin/audit"' + on('audit') + '>Audit</a>' +
      '<a href="#/admin/users"' + on('users') + '>Users</a>' +
      '<a href="#/admin/settings"' + on('settings') + '>Settings</a>' +
      '<a href="#/">View storefront</a>' +
    '</nav>' + userArea +
  '</div></header>' +
  '<main class="fm-container fm-admin__page">' + inner + '</main>';
}

function deniedView(perm) {
  return { admin: false, title: 'Permission denied',
    html: layoutPublic('Permission denied',
      '<div class="fm-empty" role="alert"><h2>Permission denied</h2>' +
      '<p class="fm-muted">This area requires <span class="fm-mono">' + esc(perm) + '</span>. ' +
      'Switch persona in the demo banner (deny-by-default, PRD §3.2 — UI hiding is not enforcement).</p></div>') };
}

function notFoundView() {
  return { admin: false, title: 'Not found',
    html: layoutPublic('Not found',
      '<div class="fm-empty" role="alert"><h2>404 — not found</h2><p class="fm-muted">The page you asked for does not exist in this demo.</p></div>') };
}
