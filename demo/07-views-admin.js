/* ============================================================
   FontMarket demo — admin views (deny-by-default tiles, ADM).
   Mirrors app/Views/admin/* of the real app.
   ============================================================ */

/* ---- umbrella dashboard (permission tiles only) ---- */

function viewAdminDashboard() {
  var tiles = '';
  tiles += '<div class="fm-kpi"><div class="fm-kpi__label">Moderation queue</div><div class="fm-kpi__value">' + state.products.filter(function (p) { return p.status === 'submitted' || p.status === 'under_review'; }).length + '</div><div class="fm-kpi__hint">products awaiting action</div></div>';
  tiles += '<div class="fm-kpi"><div class="fm-kpi__label">Orders (demo)</div><div class="fm-kpi__value">' + state.orders.length + '</div><div class="fm-kpi__hint">total monitored</div></div>';
  tiles += '<div class="fm-kpi"><div class="fm-kpi__label">Users</div><div class="fm-kpi__value">' + state.users.length + '</div><div class="fm-kpi__hint">accounts</div></div>';
  tiles += '<div class="fm-kpi"><div class="fm-kpi__label">Published families</div><div class="fm-kpi__value">' + publishedProducts().length + '</div><div class="fm-kpi__hint">live in catalog</div></div>';

  var links = [];
  if (can(PERMISSIONS.moderationDecide)) links.push('<a href="#/admin/moderation/products">Moderation queue</a>');
  if (can(PERMISSIONS.creatorAppsDecide)) links.push('<a href="#/admin/creators/applications">Creator applications</a>');
  if (can(PERMISSIONS.financeLedgerRead)) links.push('<a href="#/admin/finance">Finance</a>');
  if (can(PERMISSIONS.analyticsRead)) links.push('<a href="#/admin/analytics">Analytics</a>');
  if (can(PERMISSIONS.auditRead)) links.push('<a href="#/admin/audit">Audit viewer</a>');
  if (can(PERMISSIONS.usersManage)) links.push('<a href="#/admin/users">Users monitor</a>');
  if (can(PERMISSIONS.settingsManage)) links.push('<a href="#/admin/settings">Settings</a>');
  if (can(PERMISSIONS.couponsManage)) links.push('<a href="#/admin/promotions/coupons">Coupons</a>');

  var financeTable = '';
  if (can(PERMISSIONS.financeLedgerRead)) {
    var gross = state.ledger.filter(function (l) { return l.kind === 'order.gross'; }).reduce(function (n, l) { return n + l.amount_minor; }, 0);
    var commission = state.ledger.filter(function (l) { return l.kind === 'order.commission'; }).reduce(function (n, l) { return n + l.amount_minor; }, 0);
    var payable = state.ledger.filter(function (l) { return l.kind === 'order.payable'; }).reduce(function (n, l) { return n + l.amount_minor; }, 0);
    financeTable = '<section><h2>Finance (ledger-derived)</h2><table class="fm-table"><thead><tr><th>Currency</th><th>Gross</th><th>Commission</th><th>Refunds</th><th>Adjustments</th><th>Payable</th><th>Paid out</th></tr></thead>' +
      '<tbody><tr><td>USD</td><td>' + esc(money(gross, 'USD')) + '</td><td>' + esc(money(commission, 'USD')) + '</td><td>' + esc(money(0, 'USD')) + '</td><td>' + esc(money(0, 'USD')) + '</td><td>' + esc(money(payable, 'USD')) + '</td><td>' + esc(money(185000, 'USD')) + '</td></tr></tbody></table></section>';
  }

  var auditSummary = '';
  if (can(PERMISSIONS.auditRead)) {
    auditSummary = '<section><h2>Audit summary — recent actions</h2><table class="fm-table"><thead><tr><th>Action</th><th>Count</th></tr></thead><tbody>' +
      topActions(5).map(function (r) { return '<tr><td class="fm-mono">' + esc(r.action) + '</td><td>' + r.count + '</td></tr>'; }).join('') +
      '</tbody></table></section>';
  }

  if (links.length === 0) {
    var inner = '<h1>Admin</h1><div class="fm-empty" role="alert"><h2>No admin capabilities</h2><p class="fm-muted">Your persona holds no admin permission. Switch to Moderator, Finance or Admin in the banner.</p></div>';
    return { admin: true, title: 'Admin', html: layoutAdmin('Admin', inner) };
  }

  var inner2 = flashHtml() + '<h1>Admin</h1>' +
    '<p class="fm-muted">Umbrella dashboard — tiles render only for permissions the actor holds.</p>' +
    '<ul style="margin:10px 0 4px">' + links.map(function (l) { return '<li>' + l + '</li>'; }).join('') + '</ul>' +
    '<div class="fm-kpis">' + tiles + '</div>' + financeTable + auditSummary;
  return { admin: true, title: 'Admin', html: layoutAdmin('Admin', inner2) };
}

function topActions(n) {
  var counts = {};
  state.audit.forEach(function (a) { counts[a.action] = (counts[a.action] || 0) + 1; });
  return Object.keys(counts).map(function (k) { return { action: k, count: counts[k] }; })
    .sort(function (a, b) { return b.count - a.count; }).slice(0, n);
}

/* ---- moderation queue (CAT-007) ---- */

function viewModeration() {
  if (!can(PERMISSIONS.moderationDecide)) return deniedViewAdmin('moderation.products.decide');
  var queue = state.products.filter(function (p) { return ['submitted', 'under_review', 'changes_requested', 'suspended'].indexOf(p.status) !== -1; });
  var canDecide = can(PERMISSIONS.moderationDecide);
  var canSuspend = can(PERMISSIONS.moderationSuspend);

  var rows = queue.map(function (p) {
    var actions = '';
    if (p.status === 'submitted' && canDecide) actions = '<button type="button" class="fm-btn fm-btn--ghost fm-btn--small" onclick="demoModeration(' + p.id + ', \'pickup\')">Pick up</button>';
    if (p.status === 'under_review' && canDecide) {
      actions = '<button type="button" class="fm-btn fm-btn--small" onclick="demoModeration(' + p.id + ', \'approve\')">Approve</button> ' +
        '<button type="button" class="fm-btn fm-btn--ghost fm-btn--small" onclick="demoModeration(' + p.id + ', \'reject\')">Reject</button> ' +
        '<button type="button" class="fm-btn fm-btn--ghost fm-btn--small" onclick="demoModeration(' + p.id + ', \'request-changes\')">Request changes</button>';
    }
    if (p.status === 'approved' && canDecide) actions = '<button type="button" class="fm-btn fm-btn--small" onclick="demoProductPublish(' + p.id + ')">Publish</button>';
    return '<tr><td><strong>' + esc(p.display_name) + '</strong><br><span class="fm-muted">' + esc(p.foundry) + '</span><br><span class="fm-mono">/catalog/products/' + esc(p.slug) + '</span></td>' +
      '<td>' + productStatusBadge(p.status) + '</td>' +
      '<td class="fm-mono">v' + p.version + '</td>' +
      '<td>' + esc(p.updated_at) + '</td>' +
      '<td class="fm-actions">' + actions + '</td></tr>';
  }).join('');

  var published = publishedProducts();
  var suspendRows = canSuspend ? published.slice(0, 4).map(function (p) {
    return '<tr><td><strong>' + esc(p.display_name) + '</strong></td><td>' + productStatusBadge(p.status) + '</td>' +
      '<td><button type="button" class="fm-btn fm-btn--ghost fm-btn--small" onclick="demoModeration(' + p.id + ', \'suspend\')">Suspend</button></td></tr>';
  }).join('') : '';

  var inner = flashHtml() + '<h1>Product moderation</h1>' +
    (queue.length === 0 ? '<div class="fm-empty"><p>No products waiting for moderation right now.</p></div>'
      : '<table class="fm-table"><thead><tr><th>Product</th><th>Status</th><th>Version</th><th>Updated</th><th>Decisions</th></tr></thead><tbody>' + rows + '</tbody></table>') +
    '<p class="fm-muted">Every decision stores actor, timestamp, reason code, note and product version; approve → the creator publishes (CAT-007).</p>' +
    (canSuspend ? '<section><h2>Published products (suspend)</h2>' +
      (suspendRows ? '<table class="fm-table"><thead><tr><th>Product</th><th>Status</th><th>Actions</th></tr></thead><tbody>' + suspendRows + '</tbody></table>' : '') + '</section>' : '');
  return { admin: true, title: 'Product moderation', html: layoutAdmin('Product moderation', inner, 'moderation') };
}

function deniedViewAdmin(perm) {
  return { admin: true, title: 'Permission denied',
    html: layoutAdmin('Permission denied',
      '<div class="fm-empty" role="alert"><h2>Permission denied</h2>' +
      '<p class="fm-muted">You need <span class="fm-mono">' + esc(perm) + '</span> to view this page. Switch persona in the demo banner.</p></div>') };
}

/* ---- creator applications (CRT) ---- */

function viewCreatorApps() {
  if (!can(PERMISSIONS.creatorAppsDecide)) return deniedViewAdmin('creator.applications.decide');
  var rows = state.creatorApps.map(function (a) {
    var actions = '';
    if (a.status === 'pending') {
      actions = '<button type="button" class="fm-btn fm-btn--small" onclick="demoCreatorApp(' + a.id + ', \'approve\')">Approve</button> ' +
        '<button type="button" class="fm-btn fm-btn--ghost fm-btn--small" onclick="demoCreatorApp(' + a.id + ', \'reject\')">Reject</button>';
    }
    return '<tr><td><strong>' + esc(a.store_name) + '</strong><br><span class="fm-muted">' + esc(a.user_email) + '</span></td>' +
      '<td>' + esc(a.motivation) + '</td>' +
      '<td>' + badge(a.status, a.status === 'approved' ? 'ok' : (a.status === 'rejected' ? 'bad' : 'warn')) + '</td>' +
      '<td>' + esc(a.submitted_at) + '</td>' +
      '<td class="fm-actions">' + actions + '</td></tr>';
  }).join('');
  var inner = flashHtml() + '<h1>Creator applications</h1>' +
    '<p class="fm-muted">Decisions lock the application row (SELECT … FOR UPDATE) and provision the store profile + outbox event + audit log atomically (CRT-001/002).</p>' +
    '<table class="fm-table"><thead><tr><th>Store</th><th>Motivation</th><th>Status</th><th>Submitted</th><th>Decision</th></tr></thead><tbody>' + rows + '</tbody></table>';
  return { admin: true, title: 'Creator applications', html: layoutAdmin('Creator applications', inner, 'creatorapps') };
}

/* ---- coupons (MKT) ---- */

function viewCoupons() {
  if (!can(PERMISSIONS.couponsManage)) return deniedViewAdmin('promotions.coupons.manage');
  var rows = state.coupons.map(function (c) {
    return '<tr><td class="fm-mono"><strong>' + esc(c.code) + '</strong></td>' +
      '<td>' + c.kind + ' ' + c.value + '%</td>' +
      '<td>' + c.redemptions + ' / ' + c.max_redemptions + '</td>' +
      '<td>' + (c.active ? badge('active', 'ok') : badge('inactive', 'bad')) + '</td>' +
      '<td>' + esc(c.expires_at) + '</td>' +
      '<td><button type="button" class="fm-btn fm-btn--ghost fm-btn--small" onclick="demoCouponToggle(' + c.id + ')">' + (c.active ? 'Deactivate' : 'Activate') + '</button></td></tr>';
  }).join('');
  var inner = flashHtml() + '<h1>Coupons</h1>' +
    '<table class="fm-table"><thead><tr><th>Code</th><th>Discount</th><th>Redemptions</th><th>Status</th><th>Expires</th><th>Actions</th></tr></thead><tbody>' + rows + '</tbody></table>' +
    '<section><h2>Create coupon</h2><form class="fm-form" onsubmit="return demoCouponCreate(event)" style="max-width:420px">' +
    '<label>Code<input name="code" required maxlength="40" placeholder="SPRING20"></label>' +
    '<label>Percent off<input name="value" type="number" min="1" max="90" value="20" required></label>' +
    '<button type="submit" class="fm-btn">Create</button></form></section>';
  return { admin: true, title: 'Coupons', html: layoutAdmin('Coupons', inner, 'coupons') };
}

/* ---- finance (FIN) ---- */

function viewFinance() {
  if (!can(PERMISSIONS.financeLedgerRead)) return deniedViewAdmin('finance.ledger.read');
  var gross = state.ledger.filter(function (l) { return l.kind === 'order.gross'; }).reduce(function (n, l) { return n + l.amount_minor; }, 0);
  var commission = state.ledger.filter(function (l) { return l.kind === 'order.commission'; }).reduce(function (n, l) { return n + l.amount_minor; }, 0);
  var payable = state.ledger.filter(function (l) { return l.kind === 'order.payable'; }).reduce(function (n, l) { return n + l.amount_minor; }, 0);
  var rows = state.ledger.map(function (l) {
    return '<tr><td>' + esc(l.ts) + '</td><td class="fm-mono">' + esc(l.kind) + '</td><td class="fm-mono">' + esc(l.order) + '</td>' +
      '<td>' + esc(l.debit) + '</td><td>' + esc(l.credit) + '</td><td class="fm-money">' + esc(money(l.amount_minor, l.currency)) + '</td></tr>';
  }).join('');
  var inner = flashHtml() + '<h1>Finance overview</h1>' +
    '<h2>Totals — demo window</h2>' +
    '<table class="fm-table"><caption class="fm-muted">USD</caption><thead><tr><th>Gross sales</th><th>Commission</th><th>Refunds</th><th>Adjustments</th><th>Payable</th><th>Paid out</th></tr></thead>' +
    '<tbody><tr><td>' + esc(money(gross, 'USD')) + '</td><td>' + esc(money(commission, 'USD')) + '</td><td>' + esc(money(0, 'USD')) + '</td><td>' + esc(money(0, 'USD')) + '</td><td>' + esc(money(payable, 'USD')) + '</td><td>' + esc(money(185000, 'USD')) + '</td></tr></tbody></table>' +
    '<h2>Double-entry ledger (every order paid appends rows)</h2>' +
    '<table class="fm-table"><thead><tr><th>Time</th><th>Kind</th><th>Order</th><th>Debit</th><th>Credit</th><th>Amount</th></tr></thead><tbody>' + rows + '</tbody></table>' +
    '<p class="fm-muted">Balances are ledger-derived, never mutated in place (PRD §1.4 auditable finance; commission model DEC-010 TBD → 0% in demo unless you set it in Settings).</p>';
  return { admin: true, title: 'Finance overview', html: layoutAdmin('Finance overview', inner, 'finance') };
}

function viewPayouts() {
  if (!can(PERMISSIONS.financeLedgerRead)) return deniedViewAdmin('finance.ledger.read');
  var rows = state.payouts.map(function (p) {
    var actions = (p.status === 'pending' && can(PERMISSIONS.financePayoutsApprove))
      ? '<button type="button" class="fm-btn fm-btn--small" onclick="demoPayoutApprove(' + p.id + ')">Approve &amp; process</button>'
      : '';
    return '<tr><td class="fm-mono">#' + p.id + '</td><td>' + esc(p.creator) + '</td>' +
      '<td class="fm-money">' + esc(money(p.amount_minor, p.currency)) + '</td>' +
      '<td>' + badge(p.status, p.status === 'processed' ? 'ok' : 'warn') + '</td>' +
      '<td>' + esc(p.requested_at) + '</td><td>' + actions + '</td></tr>';
  }).join('');
  var inner = flashHtml() + '<h1>Payouts</h1>' +
    '<table class="fm-table"><thead><tr><th>Ref</th><th>Creator</th><th>Amount</th><th>Status</th><th>Requested</th><th>Actions</th></tr></thead><tbody>' + rows + '</tbody></table>' +
    '<p class="fm-muted">Real bank payouts are a production gap (PRODUCTION_GAPS / PV-08) — the demo marks requests processed.</p>';
  return { admin: true, title: 'Payouts', html: layoutAdmin('Payouts', inner, 'finance') };
}

function viewReconciliation() {
  if (!can(PERMISSIONS.financeLedgerRead)) return deniedViewAdmin('finance.ledger.read');
  var rows = state.orders.map(function (o) {
    var paid = o.status === 'paid';
    return '<tr><td class="fm-mono">' + esc(o.number) + '</td><td>' + orderBadge(o.status) + '</td>' +
      '<td class="fm-money">' + esc(money(o.total_minor, o.currency)) + '</td>' +
      '<td>' + (paid ? esc(money(o.total_minor, o.currency)) : '—') + '</td>' +
      '<td>' + (paid ? badge('matched', 'ok') : badge('pending', 'warn')) + '</td></tr>';
  }).join('');
  var inner = flashHtml() + '<h1>Reconciliation</h1>' +
    '<p class="fm-muted">Internal ledger vs provider report (PAY-006). Zero mismatches is the reliability KPI.</p>' +
    '<table class="fm-table"><thead><tr><th>Order</th><th>Status</th><th>Ledger total</th><th>Provider</th><th>Match</th></tr></thead><tbody>' + rows + '</tbody></table>';
  return { admin: true, title: 'Reconciliation', html: layoutAdmin('Reconciliation', inner, 'finance') };
}

/* ---- audit viewer (Admin & Audit) ---- */

function viewAudit() {
  if (!can(PERMISSIONS.auditRead)) return deniedViewAdmin('admin.audit.read');
  var rows = state.audit.map(function (a) {
    return '<tr><td>' + esc(a.ts) + '</td><td>' + esc(a.actor) + '</td>' +
      '<td class="fm-mono">' + esc(a.action) + '</td><td>' + esc(a.target) + '</td><td class="fm-muted">' + esc(a.detail) + '</td></tr>';
  }).join('');
  var inner = flashHtml() + '<h1>Audit viewer</h1>' +
    '<p class="fm-muted">Scrubbed, append-only trail. Every demo mutation you perform lands here with actor + timestamp (auditWriter contract).</p>' +
    '<table class="fm-table"><thead><tr><th>Time</th><th>Actor</th><th>Action</th><th>Target</th><th>Detail</th></tr></thead><tbody>' + rows + '</tbody></table>';
  return { admin: true, title: 'Audit', html: layoutAdmin('Audit', inner, 'audit') };
}

/* ---- users monitor ---- */

function viewUsers() {
  if (!can(PERMISSIONS.usersManage)) return deniedViewAdmin('admin.users.manage');
  var rows = state.users.map(function (u) {
    return '<tr><td class="fm-mono">#' + u.id + '</td><td>' + esc(u.email) + '</td>' +
      '<td>' + u.groups.map(function (g) { return badge(g); }).join(' ') + '</td>' +
      '<td>' + esc(u.joined) + '</td><td>' + u.orders + '</td></tr>';
  }).join('');
  var inner = flashHtml() + '<h1>Users monitor</h1>' +
    '<table class="fm-table"><thead><tr><th>ID</th><th>Email</th><th>Groups</th><th>Joined</th><th>Orders</th></tr></thead><tbody>' + rows + '</tbody></table>';
  return { admin: true, title: 'Users', html: layoutAdmin('Users', inner, 'users') };
}

/* ---- analytics (§6.12) ---- */

function viewAnalytics() {
  if (!can(PERMISSIONS.analyticsRead)) return deniedViewAdmin('analytics.read');
  var ev = state.analytics.events;
  var eventRows = Object.keys(ev).sort().map(function (k) {
    return '<tr><td class="fm-mono">' + esc(k) + '</td><td>' + ev[k].toLocaleString('en-US') + '</td></tr>';
  }).join('');
  var searchRows = Object.keys(state.analytics.searches).sort(function (a, b) { return state.analytics.searches[b] - state.analytics.searches[a]; }).map(function (k) {
    return '<tr><td>' + esc(k) + '</td><td>' + state.analytics.searches[k] + '</td></tr>';
  }).join('');

  var f = state.analytics.funnel;
  function bar(label, value, max) {
    var w = Math.max(2, Math.round(value / max * 100));
    return '<div style="display:grid;grid-template-columns:180px 1fr 70px;gap:10px;align-items:center;margin:6px 0">' +
      '<span class="fm-muted" style="font-size:.84rem">' + esc(label) + '</span>' +
      '<div style="background:var(--fm-brand-soft);border-radius:6px;height:14px"><div style="width:' + w + '%;height:14px;border-radius:6px;background:var(--fm-brand)"></div></div>' +
      '<strong class="fm-money">' + value.toLocaleString('en-US') + '</strong></div>';
  }
  var funnelHtml = bar('Product viewed', f.viewed, f.viewed) + bar('Specimen interacted', f.interacted, f.viewed) +
    bar('Added to cart', f.added, f.viewed) + bar('Checkout started', f.checkout, f.viewed) + bar('Order paid', f.paid, f.viewed);

  var days = state.analytics.last14;
  var maxD = Math.max.apply(null, days);
  var chart = '<svg class="fm-chart" viewBox="0 0 420 120" role="img" aria-label="Daily paid orders, last 14 days">' +
    days.map(function (d, i) {
      var h = Math.round(d / maxD * 90);
      var x = 10 + i * 29;
      return '<rect x="' + x + '" y="' + (100 - h) + '" width="22" height="' + h + '" rx="3" fill="#2451d8" opacity="0.85"><title>' + d + '</title></rect>';
    }).join('') + '<line x1="8" y1="101" x2="412" y2="101" stroke="#e3e7ee"/>' +
    '<text x="10" y="115">14 days ago</text><text x="360" y="115">today</text></svg>';

  var inner = flashHtml() + '<h1>Analytics</h1>' +
    '<section><h2>Funnel (demo + live counters)</h2>' + funnelHtml +
    '<p class="fm-muted">Specimen interactions you trigger in the storefront increment <span class="fm-mono">catalog.specimen_interacted</span> live — try it.</p></section>' +
    '<section><h2>Daily paid orders</h2>' + chart + '</section>' +
    '<section><h2>Event counts</h2><table class="fm-table"><thead><tr><th>Event</th><th>Count</th></tr></thead><tbody>' + eventRows + '</tbody></table></section>' +
    '<section><h2>Top searches (last window)</h2><table class="fm-table"><thead><tr><th>Query</th><th>Count</th></tr></thead><tbody>' + searchRows + '</tbody></table>' +
    '<p class="fm-muted">PII-safe: queries are truncated and not linked to identities (SRC-004).</p></section>';
  return { admin: true, title: 'Analytics', html: layoutAdmin('Analytics', inner, 'analytics') };
}

/* ---- settings (SettingsCatalog keys) ---- */

function viewSettings() {
  if (!can(PERMISSIONS.settingsManage)) return deniedViewAdmin('admin.settings.manage');
  var s = state.settings;
  var inner = flashHtml() + '<h1>Marketplace settings</h1>' +
    '<form class="fm-form" onsubmit="return demoSettingsSave(event)" style="max-width:560px">' +
      '<label>siteName (DEC-001 TBD)<input name="siteName" value="' + esc(s.siteName) + '" required></label>' +
      '<label>platformFeePercent — null = fee OFF (DEC-010 TBD)<input name="platformFeePercent" value="' + (s.platformFeePercent == null ? '' : s.platformFeePercent) + '" type="number" min="0" max="50" step="0.1" placeholder="empty = OFF"></label>' +
      '<label>downloadAttemptLimit — 0 = uncapped<input name="downloadAttemptLimit" value="' + s.downloadAttemptLimit + '" type="number" min="0" max="100"></label>' +
      '<label>downloadUrlTtlSeconds (bounds 30–3600)<input name="downloadUrlTtlSeconds" value="' + s.downloadUrlTtlSeconds + '" type="number" min="30" max="3600"></label>' +
      '<label>defaultCurrency (allow-list IDR/USD — DEC-008)<select name="defaultCurrency"><option' + (s.defaultCurrency === 'USD' ? ' selected' : '') + '>USD</option><option' + (s.defaultCurrency === 'IDR' ? ' selected' : '') + '>IDR</option></select></label>' +
      '<label style="display:flex;gap:8px;align-items:center"><input type="checkbox" name="maintenanceMode" style="width:auto"' + (s.maintenanceMode ? ' checked' : '') + '> maintenanceMode — takes the storefront offline</label>' +
      '<p class="fm-muted">activePaymentProviders = ["fake"] (DEC-006 closed → PayPal ADR-0021; sandbox uses the fake provider).</p>' +
      '<button type="submit" class="fm-btn">Save settings</button>' +
    '</form>' +
    '<p class="fm-muted" style="margin-top:12px">An omitted optional field leaves the stored value UNCHANGED (PM7-SET-04); changes write audit rows and land in the audit viewer.</p>';
  return { admin: true, title: 'Settings', html: layoutAdmin('Settings', inner, 'settings') };
}

/* ---- taxonomy / collections / licenses / notifications / reviews (light) ---- */

function viewTaxonomy() {
  if (!can(PERMISSIONS.taxonomyManage)) return deniedViewAdmin('catalog.taxonomy.manage');
  var inner = '<h1>Taxonomy</h1>' +
    '<section><h2>Categories</h2><table class="fm-table"><thead><tr><th>Name</th><th>Slug</th><th>Active</th><th>Published products</th></tr></thead><tbody>' +
    CATEGORIES.map(function (c) {
      return '<tr><td>' + esc(c.name) + '</td><td class="fm-mono">' + esc(c.slug) + '</td><td>' + badge('active', 'ok') + '</td><td>' + publishedProducts().filter(function (p) { return p.category === c.slug; }).length + '</td></tr>';
    }).join('') + '</tbody></table></section>' +
    '<section><h2>Tags</h2><table class="fm-table"><thead><tr><th>Name</th><th>Slug</th><th>Active</th></tr></thead><tbody>' +
    TAGS.map(function (t) { return '<tr><td>' + esc(t.name) + '</td><td class="fm-mono">' + esc(t.slug) + '</td><td>' + badge('active', 'ok') + '</td></tr>'; }).join('') + '</tbody></table></section>' +
    '<p class="fm-muted">Seeded by TaxonomyDemoSeeder — the only business-adjacent seed in the repo (neutral taxonomy, no products).</p>';
  return { admin: true, title: 'Taxonomy', html: layoutAdmin('Taxonomy', inner, 'moderation') };
}

function viewAdminCollections() {
  if (!can(PERMISSIONS.collectionsManage)) return deniedViewAdmin('catalog.collections.manage');
  var inner = '<h1>Collections</h1>' +
    COLLECTIONS.map(function (c) {
      return '<section><h2>' + esc(c.name) + ' <span class="fm-muted fm-mono">/' + esc(c.slug) + '</span></h2>' +
        '<p class="fm-muted">' + esc(c.description) + '</p>' +
        '<p>' + c.items.map(function (s) { var p = productBySlug(s); return p ? badge(p.display_name) : badge(s + ' (missing)', 'bad'); }).join(' ') + '</p></section>';
    }).join('');
  return { admin: true, title: 'Collections', html: layoutAdmin('Collections', inner, 'moderation') };
}

function viewLicenses() {
  if (!can(PERMISSIONS.settingsManage)) return deniedViewAdmin('admin.settings.manage');
  var inner = '<h1>License templates</h1>' +
    '<p class="fm-muted">Templates are data-driven; the platform ships NO invented terms (DEC-013). These three are demo-only placeholders.</p>' +
    '<table class="fm-table"><thead><tr><th>Name</th><th>Description</th><th>Price basis</th><th>Active</th></tr></thead><tbody>' +
    LICENSE_TEMPLATES.map(function (t) {
      return '<tr><td><strong>' + esc(t.name) + '</strong></td><td class="fm-muted">' + esc(t.description) + '</td><td>×' + t.multiplier + ' of product base</td><td>' + badge('active', 'ok') + '</td></tr>';
    }).join('') + '</tbody></table>';
  return { admin: true, title: 'License templates', html: layoutAdmin('License templates', inner, 'settings') };
}

function viewNotifications() {
  if (!can(PERMISSIONS.notifTemplates)) return deniedViewAdmin('notification.templates.manage');
  var inner = '<h1>Notification templates</h1>' +
    '<p class="fm-muted">Transactional outbox: templates render into a sandboxed preview iframe in the real admin (NOT-002).</p>' +
    '<table class="fm-table"><thead><tr><th>Key</th><th>Version</th><th>Updated</th></tr></thead><tbody>' +
    '<tr><td class="fm-mono">order.paid_receipt</td><td>v4</td><td>2026-12-18</td></tr>' +
    '<tr><td class="fm-mono">creator.application_decision</td><td>v2</td><td>2026-12-05</td></tr>' +
    '<tr><td class="fm-mono">payout.processed</td><td>v1</td><td>2026-11-29</td></tr>' +
    '</tbody></table>';
  return { admin: true, title: 'Notification templates', html: layoutAdmin('Notification templates', inner, 'settings') };
}

function viewAdminReviews() {
  if (!can(PERMISSIONS.reviewsModerate)) return deniedViewAdmin('engagement.reviews.moderate');
  var rows = [];
  Object.keys(REVIEWS).forEach(function (slug) {
    REVIEWS[slug].forEach(function (r) { rows.push({ slug: slug, r: r }); });
  });
  var inner = '<h1>Review moderation</h1>' +
    '<table class="fm-table"><thead><tr><th>Review</th><th>Product</th><th>Author</th><th>Rating</th><th>Status</th><th>Actions</th></tr></thead><tbody>' +
    rows.map(function (x) {
      return '<tr><td><strong>' + esc(x.r.title) + '</strong><br><span class="fm-muted">' + esc(x.r.body) + '</span></td>' +
        '<td><a href="#/catalog/products/' + esc(x.slug) + '">' + esc(x.slug) + '</a></td>' +
        '<td>' + esc(x.r.author) + '</td><td>' + stars(x.r.rating) + '</td>' +
        '<td>' + badge(x.r.status, 'ok') + '</td>' +
        '<td><button type="button" class="fm-btn fm-btn--ghost fm-btn--small" onclick="demoReviewHide(' + x.r.id + ')">Hide</button></td></tr>';
    }).join('') + '</tbody></table>';
  return { admin: true, title: 'Review moderation', html: layoutAdmin('Review moderation', inner, 'moderation') };
}
