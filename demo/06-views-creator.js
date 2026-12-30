/* ============================================================
   FontMarket demo — creator views.
   Mirrors app/Views/creator/* (apply, store, products, assets,
   sales, payout).
   ============================================================ */

var PRODUCT_STATUS_LABELS = {
  draft: 'Draft', submitted: 'Submitted', under_review: 'Under review', changes_requested: 'Changes requested',
  approved: 'Approved', published: 'Published', suspended: 'Suspended', rejected: 'Rejected', archived: 'Archived'
};
function productStatusBadge(status) {
  var map = { published: 'ok', approved: 'ok', draft: '', submitted: 'warn', under_review: 'warn', changes_requested: 'warn', suspended: 'bad', rejected: 'bad', archived: '' };
  return badge(PRODUCT_STATUS_LABELS[status] || status, map[status] || '');
}

function viewCreatorApply() {
  if (!isAuthed()) return deniedView('creator.self.read');
  var alreadyCreator = can(PERMISSIONS.creatorSelfRead);
  var inner = flashHtml() + '<section style="margin-top:18px;max-width:640px"><h1>Become a creator</h1>' +
    (alreadyCreator
      ? '<div class="fm-flash fm-flash--ok">You already hold the creator capability — open <a href="#/creator/products">Your products</a>.</div>'
      : '<p class="fm-muted">Applications are serialized per user and decided by a moderator with a row lock — CRT-001/002.</p>') +
    '<form class="fm-form" onsubmit="return demoApplyCreator(event)">' +
      '<label>Store name<input name="store_name" required maxlength="120" placeholder="e.g. Letter Lab"></label>' +
      '<label>Motivation (reaches the reviewer)<textarea name="motivation" required maxlength="2000" placeholder="Tell the reviewers about your type work…"></textarea></label>' +
      '<button type="submit" class="fm-btn"' + (alreadyCreator ? ' disabled' : '') + '>Submit application</button>' +
    '</form></section>';
  return { admin: false, title: 'Become a creator', html: layoutPublic('Become a creator', inner) };
}

function viewCreatorStore() {
  if (!can(PERMISSIONS.creatorSelfRead)) return deniedView('creator.self.read');
  var inner = flashHtml() + '<section style="margin-top:18px;max-width:640px"><h1>Your store profile</h1>' +
    '<form class="fm-form" onsubmit="return demoStoreSave(event)">' +
      '<label>Store name<input name="name" value="Ghost Foundry" required></label>' +
      '<label>Public slug<input name="slug" value="ghost-foundry" required></label>' +
      '<label>Bio<textarea name="bio">Independent type studio working between Jakarta and Berlin.</textarea></label>' +
      '<button type="submit" class="fm-btn">Save store</button>' +
    '</form>' +
    '<p class="fm-muted" style="margin-top:10px">UpdateStore runs inside an atomic transaction with the audit boundary (PM-RIDER-01 / CRE-03).</p></section>';
  return { admin: false, title: 'Your store', html: layoutPublic('Your store', inner) };
}

function viewCreatorProducts() {
  if (!can(PERMISSIONS.creatorSelfRead)) return deniedView('creator.self.read');
  var mine = state.products.filter(function (p) { return p.creator_slug === 'ghost-foundry'; });
  var rows = mine.map(function (p) {
    var actions = '';
    if (p.status === 'draft') actions = '<button type="button" class="fm-btn fm-btn--ghost fm-btn--small" onclick="demoProductSubmit(' + p.id + ')">Submit for review</button>';
    if (p.status === 'changes_requested') actions = '<button type="button" class="fm-btn fm-btn--ghost fm-btn--small" onclick="demoProductSubmit(' + p.id + ')">Resubmit</button>';
    if (p.status === 'approved') actions = '<button type="button" class="fm-btn fm-btn--small" onclick="demoProductPublish(' + p.id + ')">Publish</button>';
    if (p.status === 'published') actions = '<button type="button" class="fm-btn fm-btn--ghost fm-btn--small" onclick="demoProductArchive(' + p.id + ')">Archive</button>';
    return '<tr><td><strong>' + esc(p.display_name) + '</strong><br><span class="fm-muted">' + esc(p.short_description) + '</span></td>' +
      '<td>' + productStatusBadge(p.status) + '</td>' +
      '<td class="fm-mono">v' + p.version + '</td>' +
      '<td class="fm-money">' + esc(money(p.price_minor, 'USD')) + '</td>' +
      '<td>' + esc(p.updated_at) + '</td>' +
      '<td class="fm-actions">' + actions + '</td></tr>';
  }).join('');
  var inner = flashHtml() + '<section class="fm-creator-products" style="margin-top:18px">' +
    '<header style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap"><h1>Your products</h1>' +
    '<span class="fm-muted">Signed in as Ghost Foundry — every status is visible to the owner; drafts are never public (CAT-001).</span></header>' +
    '<table class="fm-table"><thead><tr><th>Product</th><th>Status</th><th>Version</th><th>Price</th><th>Updated</th><th>Actions</th></tr></thead><tbody>' + rows + '</tbody></table>' +
    '<div class="fm-panel"><h2>New font family product</h2>' +
    '<form class="fm-form" onsubmit="return demoProductCreate(event)">' +
      '<label>Family name<input name="family" required maxlength="120" placeholder="e.g. Senja Slab"></label>' +
      '<label>Short description<input name="short" required maxlength="191"></label>' +
      '<label>Base price (USD, minor units)<input name="price" type="number" min="100" step="100" value="4900" required></label>' +
      '<label>Category<select name="category">' + CATEGORIES.map(function (c) { return '<option value="' + c.slug + '">' + c.name + '</option>'; }).join('') + '</select></label>' +
      '<button type="submit" class="fm-btn">Save draft</button> ' +
      '<span class="fm-muted">Creates a draft (CAT-001) — submission enters moderation (CAT-007).</span>' +
    '</form></div></section>';
  return { admin: false, title: 'Your products', html: layoutPublic('Your products', inner) };
}

function viewCreatorAssets() {
  if (!can(PERMISSIONS.assetsUpload)) return deniedView('assets.upload');
  var mine = state.products.filter(function (p) { return p.creator_slug === 'ghost-foundry'; });
  var rows = mine.map(function (p) {
    return '<tr><td>' + esc(p.display_name) + '</td><td class="fm-mono">' + (p.status === 'published' || p.status === 'submitted' ? 'v' + p.version + ' · OTF+WOFF2' : '—') + '</td>' +
      '<td>' + (p.status === 'published' || p.status === 'submitted' ? badge('scan passed', 'ok') : badge('no upload yet', 'warn')) + '</td>' +
      '<td class="fm-muted">private-master</td></tr>';
  }).join('');
  var inner = flashHtml() + '<section style="margin-top:18px"><h1>Your assets</h1>' +
    '<p class="fm-muted">Upload sessions are presigned and staged; masters live in private storage and are never served directly (STR-001..004). The demo shows the resulting ledger only.</p>' +
    '<table class="fm-table"><thead><tr><th>Product</th><th>Latest version</th><th>Scanner</th><th>Visibility</th></tr></thead><tbody>' + rows + '</tbody></table>' +
    '<div class="fm-panel"><h2>Start an upload session (demo)</h2>' +
    '<form class="fm-form" onsubmit="return demoAssetUpload(event)">' +
      '<label>Product<select name="product">' + mine.map(function (p) { return '<option value="' + p.id + '">' + esc(p.display_name) + '</option>'; }).join('') + '</select></label>' +
      '<label>File (mock)<input name="file" value="family-v1.zip" readonly></label>' +
      '<button type="submit" class="fm-btn">Upload &amp; scan</button> ' +
      '<span class="fm-muted">Simulates: initiated → uploading → quarantined → scanning → validated → ready.</span>' +
    '</form></div></section>';
  return { admin: false, title: 'Your assets', html: layoutPublic('Your assets', inner) };
}

function viewCreatorSales() {
  if (!can(PERMISSIONS.creatorSelfRead)) return deniedView('creator.self.read');
  var mine = state.products.filter(function (p) { return p.creator_slug === 'ghost-foundry'; });
  var gross = mine.reduce(function (n, p) { return n + p.sales * p.price_minor; }, 0);
  var payables = 24000; /* seeded pending payout amount */

  var stmtRows = mine.map(function (p) {
    return '<tr><td>' + esc(p.display_name) + '</td><td>' + p.sales + '</td>' +
      '<td class="fm-money">' + esc(money(p.sales * p.price_minor, 'USD')) + '</td>' +
      '<td class="fm-money">' + esc(money(0, 'USD')) + '</td>' +
      '<td class="fm-money">' + esc(money(p.sales * p.price_minor, 'USD')) + '</td></tr>';
  }).join('');

  var payoutRows = state.payouts.map(function (po) {
    return '<tr><td class="fm-mono">#' + po.id + '</td><td>' + esc(po.creator) + '</td>' +
      '<td class="fm-money">' + esc(money(po.amount_minor, po.currency)) + '</td>' +
      '<td>' + badge(po.status, po.status === 'processed' ? 'ok' : 'warn') + '</td>' +
      '<td>' + esc(po.requested_at) + '</td></tr>';
  }).join('');

  var inner = flashHtml() + '<section class="fm-section" style="margin-top:18px"><h1>Your sales</h1>' +
    '<p class="fm-muted">Your earnings, statements and payout requests.</p>' +
    '<h2>Available payable</h2>' +
    '<table class="fm-table"><thead><tr><th>Currency</th><th>Payable</th></tr></thead><tbody><tr><td>USD</td><td>' + esc(money(payables, 'USD')) + '</td></tr></tbody></table>' +
    '<h2>Request a payout</h2>' +
    '<form class="fm-form" onsubmit="return demoRequestPayout(event)" style="max-width:420px">' +
      '<label>Amount<input name="amount" inputmode="decimal" placeholder="0.00" required></label>' +
      '<label>Currency<select name="currency"><option>USD</option><option>IDR</option></select></label>' +
      '<button type="submit" class="fm-btn">Request payout</button> ' +
      '<span class="fm-muted">Re-authentication required in the real app (CRE-04c); schedule/minimum = DEC-011 TBD.</span>' +
    '</form>' +
    '<h2>Statements (lifetime, demo numbers)</h2>' +
    '<table class="fm-table"><thead><tr><th>Product</th><th>Sales</th><th>Gross</th><th>Commission</th><th>Net</th></tr></thead><tbody>' + stmtRows + '</tbody></table>' +
    '<h2>Payout history (all creators — demo visibility)</h2>' +
    '<table class="fm-table"><thead><tr><th>Ref</th><th>Creator</th><th>Amount</th><th>Status</th><th>Requested</th></tr></thead><tbody>' + payoutRows + '</tbody></table>' +
    '</section>';
  return { admin: false, title: 'Your sales', html: layoutPublic('Your sales', inner) };
}

function viewCreatorPayoutProfile() {
  if (!can(PERMISSIONS.creatorSelfRead)) return deniedView('creator.self.read');
  var inner = flashHtml() + '<section style="margin-top:18px;max-width:640px"><h1>Payout profile</h1>' +
    '<p class="fm-muted">Payout identity is encrypted at rest with a user|column AAD binding (CRE-04b) and saving requires re-authentication (CRE-04c).</p>' +
    '<form class="fm-form" onsubmit="return demoPayoutProfileSave(event)">' +
      '<label>Bank / payout method<input name="method" value="Bank transfer (demo)" required></label>' +
      '<label>Account reference<input name="ref" value="ENCRYPTED••••••4821" required></label>' +
      '<label>Current password (re-auth)<input type="password" name="password" required placeholder="any value works in demo"></label>' +
      '<button type="submit" class="fm-btn">Save payout profile</button>' +
    '</form></section>';
  return { admin: false, title: 'Payout profile', html: layoutPublic('Payout profile', inner) };
}
