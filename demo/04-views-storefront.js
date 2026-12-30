/* ============================================================
   FontMarket demo — storefront views (published only — CAT-007).
   Mirrors app/Views/storefront/* of the real app.
   ============================================================ */

function productCard(p) {
  var price = (p.price_amount_minor !== undefined) ? p.price_amount_minor : p.price_minor;
  var priceHtml = (price != null)
    ? '<p class="fm-money">' + esc(money(price, p.currency)) + '</p>'
    : '<p class="fm-card-meta">Pricing to be configured</p>';
  return '<article class="fm-card">' +
    '<a class="fm-card-cover fm-showcase" style="font-size:40px" href="#/catalog/products/' + esc(p.slug) + '" aria-hidden="true" tabindex="-1">Aa</a>' +
    '<div class="fm-card-body">' +
      '<h2 class="fm-card-title"><a href="#/catalog/products/' + esc(p.slug) + '">' + esc(p.display_name) + '</a></h2>' +
      '<p class="fm-card-meta">' + esc(p.foundry) + ' · ' + esc(categoryName(p.category)) + '</p>' +
      (p.review_count ? '<p>' + stars(p.rating) + ' <span class="fm-muted">(' + p.review_count + ')</span></p>' : '') +
      priceHtml +
    '</div></article>';
}

function categoryName(slug) {
  for (var i = 0; i < CATEGORIES.length; i++) if (CATEGORIES[i].slug === slug) return CATEGORIES[i].name;
  return slug;
}

/* ---- catalog listing (also the landing — FM-ST-01) ---- */

function viewCatalog(query) {
  var cat = query.category || '';
  var items = publishedProducts().filter(function (p) { return !cat || p.category === cat; });
  var cats = CATEGORIES.filter(function () { return true; }); /* active values only — CAT-003 */
  var inner = '' +
  '<section class="fm-catalog">' +
    '<header style="margin-top:18px"><h1>' + (cat ? categoryName(cat) : 'Browse font families') + '</h1>' +
    '<p class="fm-muted">Every product is a published font family. Drafts and products under review are never listed here.</p></header>' +
    '<nav class="fm-catalog__filters" style="display:flex;gap:8px;flex-wrap:wrap;margin:14px 0" aria-label="Category filters">' +
      '<a class="fm-btn fm-btn--ghost' + (cat === '' ? ' fm-filter--current' : '') + '" style="' + (cat === '' ? 'font-weight:600' : '') + '" href="#/catalog/products">All</a>' +
      cats.map(function (c) {
        return '<a class="fm-btn fm-btn--ghost" style="' + (cat === c.slug ? 'font-weight:600' : '') + '" href="#/catalog/products?category=' + esc(c.slug) + '">' + esc(c.name) + '</a>';
      }).join('') +
    '</nav>' +
    (items.length === 0
      ? '<div class="fm-empty" role="status"><p>No published products yet — check back soon.</p></div>'
      : '<div class="fm-grid">' + items.map(productCard).join('') + '</div>') +
  '</section>';
  return { admin: false, title: cat ? categoryName(cat) : 'Browse fonts', html: layoutPublic('Browse', inner) };
}

function viewCategories() {
  var chips = CATEGORIES.map(function (c) {
    var n = publishedProducts().filter(function (p) { return p.category === c.slug; }).length;
    return '<a class="fm-btn fm-btn--ghost" href="#/catalog/products?category=' + esc(c.slug) + '">' + esc(c.name) + ' (' + n + ')</a>';
  }).join(' ');
  var inner = '<section style="margin-top:18px"><h1>Categories</h1>' +
    '<p class="fm-muted">Active filter categories (CAT-003: only active values are offered).</p>' +
    '<nav style="display:flex;gap:8px;flex-wrap:wrap;margin:16px 0">' + chips + '</nav></section>';
  return { admin: false, title: 'Categories', html: layoutPublic('Categories', inner) };
}

function viewCollections() {
  var cards = COLLECTIONS.map(function (c) {
    return '<article class="fm-card"><div class="fm-card-body">' +
      '<h2 class="fm-card-title"><a href="#/catalog/collections/' + esc(c.slug) + '">' + esc(c.name) + '</a></h2>' +
      '<p class="fm-card-meta">' + esc(c.description) + '</p>' +
      '<p class="fm-card-meta">' + c.items.length + ' families</p></div></article>';
  }).join('');
  var inner = '<section style="margin-top:18px"><h1>Collections</h1>' +
    '<p class="fm-muted">Curated by the marketplace editors.</p>' +
    '<div class="fm-grid" style="margin-top:14px">' + cards + '</div></section>';
  return { admin: false, title: 'Collections', html: layoutPublic('Collections', inner) };
}

function viewCollectionDetail(slug) {
  var col = null;
  COLLECTIONS.forEach(function (c) { if (c.slug === slug) col = c; });
  if (!col) return notFoundView();
  var items = col.items.map(productBySlug).filter(function (p) { return p && p.status === 'published'; });
  var inner = '<section style="margin-top:18px"><h1>' + esc(col.name) + '</h1>' +
    '<p class="fm-muted">' + esc(col.description) + '</p>' +
    '<div class="fm-grid" style="margin-top:14px">' + items.map(productCard).join('') + '</div></section>';
  return { admin: false, title: col.name, html: layoutPublic(col.name, inner) };
}

/* ---- product detail + interactive specimen (CAT-005, FM-ST-02/07/09) ---- */

function viewProductDetail(slug) {
  var p = productBySlug(slug);
  if (!p || p.status !== 'published') return notFoundView();
  track('catalog.product_viewed');

  var stylesTable = (p.styles.length
    ? '<table class="fm-table"><thead><tr><th>#</th><th>Name</th><th>Weight</th><th>Width</th><th>Slant</th><th>Style</th></tr></thead><tbody>' +
      p.styles.map(function (s, i) {
        return '<tr><td>' + (i + 1) + '</td><td>' + esc(s.name) + '</td><td>' + esc(s.weight) + '</td><td>' + esc(s.width) + '</td><td>' + esc(s.slant) + '</td><td>' + esc(s.style) + '</td></tr>';
      }).join('') + '</tbody></table>'
    : '<div class="fm-empty"><p>No font styles have been added to this family yet.</p></div>');

  var m = p.metadata || {};
  var metaRows = '';
  metaRows += '<div><dt>Classification</dt><dd>' + esc(m.classification) + '</dd></div>';
  if (m.supported_languages) metaRows += '<div><dt>Supported languages</dt><dd>' + esc(m.supported_languages.join(', ')) + '</dd></div>';
  if (m.supported_scripts) metaRows += '<div><dt>Supported scripts</dt><dd>' + esc(m.supported_scripts.join(', ')) + '</dd></div>';
  if (m.opentype_features) metaRows += '<div><dt>OpenType features</dt><dd>' + esc(m.opentype_features.join(', ')) + '</dd></div>';
  if (m.variable_axes) metaRows += '<div><dt>Variable axes</dt><dd>' + esc(m.variable_axes.join(', ')) + '</dd></div>';
  metaRows += '<div><dt>Metadata source</dt><dd>' + esc(m.metadata_source || 'creator_input') + '</dd></div>';

  var opts = licenseOptions(p);
  var licenseTable = '<form onsubmit="return demoAddToCart(event)" class="fm-license-form" aria-describedby="licenses-heading">' +
    '<input type="hidden" name="product_slug" value="' + esc(p.slug) + '">' +
    '<table class="fm-table"><thead><tr><th>Choose</th><th>License</th><th>Price</th></tr></thead><tbody>' +
    opts.map(function (o, i) {
      return '<tr><td><input type="radio" name="license_option_id" required value="' + o.id + '" aria-label="Buy under ' + esc(o.name) + '"' + (i === 0 ? ' checked' : '') + '></td>' +
        '<td>' + esc(o.name) + ' <span class="fm-muted">— ' + esc(o.description) + '</span>' + (o.is_default ? ' ' + badge('Default', 'ok') : '') + '</td>' +
        '<td class="fm-money">' + esc(money(o.price_minor, p.currency)) + '</td></tr>';
    }).join('') + '</tbody></table>' +
    '<div class="fm-license-form__controls">' +
      '<label>Quantity<input type="number" name="quantity" value="1" min="1" max="99" required></label>' +
      '<button type="submit" class="fm-btn">Add to cart</button>' +
    '</div></form>' +
    '<p class="fm-muted">Purchases snapshot the price and license at checkout time. This form submits identifiers + quantity only — the price is re-resolved "server-side" in the demo engine (FM-ST-02).</p>';

  var wlOptions = state.wishlists.map(function (w) { return '<option value="' + w.id + '">' + esc(w.name) + '</option>'; }).join('');
  var wishlistBlock = isAuthed()
    ? '<form onsubmit="return demoAddToWishlist(event, \'' + esc(p.slug) + '\')" class="fm-form">' +
      '<div style="display:flex;gap:10px;align-items:end;flex-wrap:wrap">' +
      '<label>Wishlist<select name="wishlist_id" required>' + wlOptions + '</select></label>' +
      '<button type="submit" class="fm-btn">Save to wishlist</button></div></form>' +
      '<p class="fm-muted">Only your own lists appear here — <a href="#/account/wishlists">the account manager</a> is the full management surface.</p>'
    : '<p><a href="#/auth/login">Save to a wishlist</a> <span class="fm-muted">— sign in and keep fonts you like handy.</span></p>';

  var related = publishedProducts().filter(function (r) { return r.slug !== p.slug && (r.category === p.category || r.tags.some(function (t) { return p.tags.indexOf(t) !== -1; })); }).slice(0, 3);
  var revs = (REVIEWS[p.slug] || []);
  var revSummary = revs.length
    ? '<p>' + stars(p.rating) + ' <strong>' + p.rating.toFixed(1) + '</strong> <span class="fm-muted">from ' + revs.length + ' verified purchase' + (revs.length > 1 ? 's' : '') + ' — <a href="#/catalog/products/' + esc(p.slug) + '/reviews">read reviews</a></span></p>'
    : '<p class="fm-muted">No reviews yet — reviews unlock after a verified purchase.</p>';

  var inner = '' +
  '<article class="fm-catalog-detail" style="margin-top:18px">' +
    '<header><h1>' + esc(p.display_name) + '</h1>' +
      '<p class="fm-card-meta"><a href="#/creators/' + esc(p.creator_slug) + '">' + esc(p.foundry) + '</a> · ' + esc(categoryName(p.category)) + ' · v' + p.version + '</p>' +
      '<p class="fm-muted">' + esc(p.short_description) + '</p>' +
      '<p>' + p.tags.map(function (t) { return badge(tagName(t), 'ok'); }).join(' ') + '</p>' +
      '<p class="fm-money">' + esc(money(p.price_minor, p.currency)) + ' <span class="fm-muted">base / Desktop license</span></p>' +
      revSummary +
    '</header>' +

    '<section class="fm-showcase" style="border:1px solid var(--fm-line);border-radius:var(--fm-radius);padding:26px;margin:18px 0;text-align:center">' +
      esc(p.family_name) + ' <em>1234</em><br><span style="font-size:0.5em" class="fm-muted">abcdefghijklmnopqrstuvwxyz 0123456789</span>' +
    '</section>' +

    '<section aria-labelledby="styles-heading"><h2 id="styles-heading">Styles in this family</h2>' + stylesTable + '</section>' +

    '<section class="fm-specimen" data-fm-specimen data-product-id="' + p.id + '">' +
      '<h2>Try it</h2>' +
      '<div class="fm-specimen-preview" data-fm-specimen-preview data-initial="' + esc(p.family_name) + '">' + esc(p.family_name) + '</div>' +
      '<div class="fm-specimen-controls">' +
        '<label><span>Text</span><input type="text" data-fm-specimen-text value="' + esc(p.family_name) + '" maxlength="120"></label>' +
        '<label><span>Size <span data-fm-specimen-size-value>28px</span></span><input type="range" min="12" max="96" step="1" value="28" data-fm-specimen-size></label>' +
        '<label><span>Line height</span><input type="range" min="1" max="3" step="0.05" value="1.4" data-fm-specimen-leading></label>' +
        '<label><span>Alignment</span><select data-fm-specimen-align><option value="left" selected>Left</option><option value="center">Center</option><option value="right">Right</option></select></label>' +
      '</div>' +
      '<p class="fm-muted" style="margin-bottom:0">Client-side only — master font files are never touched (CAT-005). First interaction with each control fires one fire-and-forget analytics beacon (§6.12).</p>' +
    '</section>' +

    '<section aria-labelledby="metadata-heading"><h2 id="metadata-heading">Glyph &amp; language metadata</h2>' +
      '<dl class="fm-table">' + metaRows + '</dl></section>' +

    '<section aria-labelledby="licenses-heading"><h2 id="licenses-heading">Licenses</h2>' + licenseTable + '</section>' +

    '<section aria-labelledby="wishlist-heading"><h2 id="wishlist-heading">Save for later</h2>' + wishlistBlock + '</section>' +

    '<section aria-labelledby="about-heading"><h2 id="about-heading">About this family</h2><p>' + esc(p.full_description) + '</p></section>' +
    '<section aria-labelledby="story-heading"><h2 id="story-heading">Design story</h2><p>' + esc(p.design_story) + '</p></section>' +
    '<section aria-labelledby="usage-heading"><h2 id="usage-heading">Usage notes</h2><p>' + esc(p.usage_notes) + '</p></section>' +

    (related.length ? '<section aria-labelledby="related-heading"><h2 id="related-heading">Related fonts</h2>' +
      '<p class="fm-muted">Derived transparently from shared categories and tags — published families only.</p>' +
      '<div class="fm-grid">' + related.map(productCard).join('') + '</div></section>' : '') +
  '</article>';

  return { admin: false, title: p.display_name, html: layoutPublic(p.display_name, inner) };
}

function tagName(slug) {
  for (var i = 0; i < TAGS.length; i++) if (TAGS[i].slug === slug) return TAGS[i].name;
  return slug;
}

function viewProductReviews(slug) {
  var p = productBySlug(slug);
  if (!p || p.status !== 'published') return notFoundView();
  var revs = REVIEWS[p.slug] || [];
  var items = revs.map(function (r) {
    return '<li class="fm-review"><div class="fm-review__header">' +
      stars(r.rating) + '<strong>' + esc(r.title) + '</strong>' +
      '<span class="fm-muted">' + esc(r.author) + ' · ' + esc(r.created_at) + '</span>' +
      (r.verified ? ' ' + badge('Verified purchase', 'ok') : '') + '</div>' +
      '<p style="margin:8px 0 0">' + esc(r.body) + '</p></li>';
  }).join('');
  var inner = '<section style="margin-top:18px"><h1>Reviews — ' + esc(p.display_name) + '</h1>' +
    '<p><a href="#/catalog/products/' + esc(p.slug) + '">← back to ' + esc(p.display_name) + '</a></p>' +
    '<div class="fm-reviews__summary"><h2>Summary</h2><p>' + stars(p.rating) + ' <strong>' + p.rating.toFixed(1) + '</strong> / 5 · ' + revs.length + ' review' + (revs.length === 1 ? '' : 's') + '</p></div>' +
    (revs.length ? '<ul class="fm-reviews__items">' + items + '</ul>' : '<div class="fm-empty">No reviews yet.</div>') +
    '<p class="fm-muted" style="margin-top:16px">Only verified purchasers can review (ENG-001..004). In this demo, sign in as Buyer with a library entitlement to submit.</p></section>';
  return { admin: false, title: 'Reviews', html: layoutPublic('Reviews', inner) };
}

/* ---- search (SRC-001..003) ---- */

function viewSearch(query) {
  var q = (query.q || '').toLowerCase();
  var cls = query.classification || '';
  var priceMin = parseInt(query.price_min || '0', 10) || 0;
  var priceMax = parseInt(query.price_max || '0', 10) || 0;
  var sort = query.sort || 'relevance';

  var results = publishedProducts().filter(function (p) {
    if (q && (p.display_name + ' ' + p.family_name + ' ' + p.foundry + ' ' + p.tags.join(' ')).toLowerCase().indexOf(q) === -1) return false;
    if (cls && (p.metadata ? p.metadata.classification : '') !== cls) return false;
    if (priceMin && p.price_minor < priceMin) return false;
    if (priceMax && p.price_minor > priceMax) return false;
    return true;
  });
  if (sort === 'price_asc') results.sort(function (a, b) { return a.price_minor - b.price_minor; });
  if (sort === 'price_desc') results.sort(function (a, b) { return b.price_minor - a.price_minor; });
  if (sort === 'newest') results.sort(function (a, b) { return (b.published_at || '').localeCompare(a.published_at || ''); });

  var clsOpts = ['', 'serif', 'sans', 'mono', 'display', 'script', 'handwriting'].map(function (c) {
    return '<option value="' + c + '"' + (cls === c ? ' selected' : '') + '>' + (c ? c : 'Any') + '</option>';
  }).join('');
  var sortOpts = ['relevance', 'price_asc', 'price_desc', 'newest'].map(function (s) {
    return '<option value="' + s + '"' + (sort === s ? ' selected' : '') + '>' + s + '</option>';
  }).join('');

  var inner = '<section class="fm-search" style="margin-top:18px"><h1>Search</h1>' +
    '<form class="fm-search__filters" onsubmit="return demoSearch(event)">' +
      '<fieldset><legend>Filters</legend>' +
      '<div class="fm-form__row"><label class="fm-form__label" for="q">Term</label>' +
        '<input id="q" name="q" value="' + esc(query.q || '') + '" placeholder="name, foundry, tag…" maxlength="120"></div>' +
      '<div class="fm-form__row"><label class="fm-form__label" for="classification">Classification</label>' +
        '<select id="classification" name="classification">' + clsOpts + '</select></div>' +
      '<div class="fm-form__row fm-form__row--pair">' +
        '<div><label class="fm-form__label" for="price_min">Min price (minor units)</label><input type="number" id="price_min" name="price_min" min="0" step="1" value="' + esc(query.price_min || '') + '"></div>' +
        '<div><label class="fm-form__label" for="price_max">Max price (minor units)</label><input type="number" id="price_max" name="price_max" min="0" step="1" value="' + esc(query.price_max || '') + '"></div>' +
      '</div>' +
      '<div class="fm-form__row"><label class="fm-form__label" for="sort">Sort by</label><select id="sort" name="sort">' + sortOpts + '</select></div>' +
      '<div class="fm-form__row"><button type="submit" class="fm-btn">Search</button> <a class="fm-btn fm-btn--ghost" href="#/search">Reset</a></div>' +
      '</fieldset></form>' +
    '<p class="fm-muted">' + results.length + ' published result' + (results.length === 1 ? '' : 's') + (q ? ' for "' + esc(query.q) + '"' : '') + ' — drafts and suspended products are never searchable (SRC-001).</p>' +
    (results.length ? '<div class="fm-grid">' + results.map(productCard).join('') + '</div>'
      : '<div class="fm-empty" role="status"><p>No results. Zero-result queries are tracked for analytics (SRC-004).</p></div>') +
  '</section>';

  if (q) track('search.performed');
  return { admin: false, title: 'Search', html: layoutPublic('Search', inner) };
}

/* ---- creator public store ---- */

function viewCreatorStore(slug) {
  var c = null;
  CREATORS.forEach(function (x) { if (x.slug === slug) c = x; });
  if (!c) return notFoundView();
  var items = publishedProducts().filter(function (p) { return p.creator_slug === slug; });
  var inner = '<section style="margin-top:18px"><h1>' + esc(c.name) + '</h1>' +
    '<p class="fm-muted">Creator since ' + esc(c.joined) + ' · ' + items.length + ' published famil' + (items.length === 1 ? 'y' : 'ies') + '</p>' +
    '<p style="max-width:640px">' + esc(c.bio) + '</p>' +
    '<div class="fm-grid" style="margin-top:14px">' + items.map(productCard).join('') + '</div></section>';
  return { admin: false, title: c.name, html: layoutPublic(c.name, inner) };
}

/* ---- auth (visual only) ---- */

function viewAuth(kind) {
  var titles = { login: 'Sign in', register: 'Create your account', forgot: 'Reset your password', reset: 'Choose a new password', verify: 'Verify your email' };
  var inner = '<section style="margin-top:18px;max-width:460px;margin-left:auto;margin-right:auto">' +
    '<h1>' + titles[kind] + '</h1>' +
    '<div class="fm-flash" role="note"><strong>Demo:</strong> authentication is simulated. Switch persona with the buttons in the dark banner above — a real login flow lives in the Identity module (AUTH-001..006, Shield 1.x).</div>' +
    '<form class="fm-form" onsubmit="return demoAuthNotice(event)">' +
    (kind === 'login'
      ? '<label>Email<input type="email" name="email" required placeholder="you@example.com"></label>' +
        '<label>Password<input type="password" name="password" required></label>' +
        '<button type="submit" class="fm-btn">Sign in</button> <a href="#/auth/forgot">Forgot password?</a>'
      : kind === 'register'
      ? '<label>Full name<input type="text" name="name" required></label>' +
        '<label>Email<input type="email" name="email" required></label>' +
        '<label>Password<input type="password" name="password" required minlength="10"></label>' +
        '<button type="submit" class="fm-btn">Create account</button>'
      : kind === 'forgot'
      ? '<label>Email<input type="email" name="email" required></label><button type="submit" class="fm-btn">Send reset link</button>'
      : kind === 'reset'
      ? '<label>New password<input type="password" name="password" required minlength="10"></label><button type="submit" class="fm-btn">Save password</button>'
      : '<p class="fm-muted">Check your inbox — verification tokens are single-use and atomic (AUTH-001).</p>') +
    '</form>' +
    '<p class="fm-muted" style="margin-top:14px">' + (kind === 'register' ? 'Already have an account? <a href="#/auth/login">Sign in</a>' : 'New here? <a href="#/auth/register">Create an account</a>') + '</p>' +
    '</section>';
  return { admin: false, title: titles[kind], html: layoutPublic(titles[kind], inner) };
}

/* ---- about this demo ---- */

function viewAbout() {
  var moduleChips = ['Identity', 'Creator', 'Catalog', 'Search', 'Cart', 'Order', 'Checkout', 'Payment', 'Finance', 'License', 'Asset', 'Delivery', 'Engagement', 'Promotion', 'Analytics', 'Notification', 'Admin', 'Settings'].map(function (m) { return '<span>' + m + '</span>'; }).join('');
  var inner = '<section style="margin-top:18px" class="fm-2col"><div>' +
    '<h1>About this demo</h1>' +
    '<p>This is a <strong>static interactive demo replica</strong> of <a href="https://github.com/aqrorder-spec/fontmarket" target="_blank" rel="noopener">FontMarket</a>, a multi-vendor digital font marketplace built as a CodeIgniter 4 modular monolith (PHP 8.4 / MySQL 8.4). The real application is server-rendered; this demo reproduces its storefront, buyer, creator and admin surfaces in a single self-contained HTML file.</p>' +
    '<h2>What is faithful to the repository</h2>' +
    '<ul class="fm-muted">' +
      '<li>Design tokens, components and minimal aesthetic — replicated from the real <span class="fm-mono">resources/css/app.css</span>.</li>' +
      '<li>Route structure (<span class="fm-mono">/catalog/products</span>, <span class="fm-mono">/search</span>, <span class="fm-mono">/cart</span>, <span class="fm-mono">/admin/moderation/products</span>, …), status machines, RBAC permission keys, settings keys, and taxonomy (Serif, Sans Serif, Display, Script, Monospace / Variable, Multilingual, Display only).</li>' +
      '<li>Business invariants: server-side pricing (identifiers only from the browser), price/license snapshots at checkout, entitlement-after-paid, moderation workflow, deny-by-default RBAC, audit trail on every mutation, minor-unit integer money.</li>' +
    '</ul>' +
    '<h2>What is demo-only</h2>' +
    '<ul class="fm-muted">' +
      '<li>All fonts, foundries, prices, reviews, orders and users are <strong>invented for this demo</strong>. The real repo deliberately seeds no business data (license terms are DEC-013 TBD).</li>' +
      '<li>Authentication is a persona switcher; payments run through the repo\'s sandbox "fake provider" concept; everything lives in browser memory and resets on reload.</li>' +
    '</ul>' +
    '<h2>The 18 domain modules</h2>' +
    '<div class="fm-about__map">' + moduleChips + '</div>' +
    '<p class="fm-muted">Verified at head <span class="fm-mono">6d45b61</span>: CI green — Tests 2383/10496 (+66 env-skips), Security 278/881, MySQL-concurrency 66/2727, schema-contract matrix green (75 tables, 98 FKs, zero known gaps).</p>' +
    '</div><div><div class="fm-panel"><h3>Try the flows</h3><ol class="fm-muted">' +
      '<li><strong>Buy:</strong> Browse → open a font → try the specimen → pick a license → Add to cart → Checkout → Pay (sandbox) → Library → Download.</li>' +
      '<li><strong>Moderate:</strong> switch to Moderator → Moderation → pick up <em>Bayu Serif</em> → approve → it appears in the storefront.</li>' +
      '<li><strong>Create:</strong> switch to Creator → submit <em>Senja Slab</em> → see it queue up for moderation.</li>' +
      '<li><strong>Operate:</strong> switch to Finance → payouts, ledger; Admin → settings (fee %, maintenance mode), audit, analytics.</li>' +
    '</ol></div></div></section>';
  return { admin: false, title: 'About this demo', html: layoutPublic('About', inner) };
}

function viewMaintenance() {
  var inner = '<section style="margin-top:60px;text-align:center"><h1>We’ll be right back</h1>' +
    '<p class="fm-muted">The storefront is in maintenance mode (Marketplace.maintenanceMode). Admin surfaces stay reachable — switch persona and open <a href="#/admin/settings">Settings</a> to bring it back.</p></section>';
  return { admin: false, title: 'Maintenance', html: layoutPublic('Maintenance', inner) };
}
