/* ============================================================
   FontMarket demo — data layer.
   NOTE: repo discipline (SPEC §3 / DEC-013) forbids seeded business
   data in the real app; everything below is DEMO-INVENTED for this
   static replica. Taxonomy (categories/tags), routes, permissions,
   settings keys, status vocabulary and group names mirror the repo.
   ============================================================ */

'use strict';

/* Permissions vocabulary — docs/permission-matrix.md (repo, verbatim keys) */
var PERMISSIONS = {
  catalogPublicRead: 'catalog.public.read',
  catalogProductsManage: 'catalog.products.manage',
  catalogProductsViewOwn: 'catalog.products.view-own',
  moderationDecide: 'moderation.products.decide',
  moderationSuspend: 'moderation.products.suspend',
  taxonomyManage: 'catalog.taxonomy.manage',
  collectionsManage: 'catalog.collections.manage',
  creatorAppsDecide: 'creator.applications.decide',
  creatorSelfRead: 'creator.self.read',
  ordersSelfRead: 'orders.self.read',
  ordersAnyRead: 'orders.any.read',
  checkoutExecute: 'checkout.execute',
  entitlementsRead: 'entitlements.self.read',
  downloadsRequest: 'downloads.request',
  financeLedgerRead: 'finance.ledger.read',
  financePayoutsRequest: 'finance.payouts.request',
  financePayoutsApprove: 'finance.payouts.approve',
  financeRefunds: 'finance.refunds.process',
  usersManage: 'admin.users.manage',
  settingsManage: 'admin.settings.manage',
  couponsManage: 'promotions.coupons.manage',
  reviewsModerate: 'engagement.reviews.moderate',
  auditRead: 'admin.audit.read',
  analyticsRead: 'analytics.read',
  assetsUpload: 'assets.upload',
  notifTemplates: 'notification.templates.manage'
};

/* RBAC groups — app/Config/AuthGroups.php (repo: admin, finance,
   moderator, creator, buyer; one user may hold several groups) */
var GROUPS = {
  buyer: ['catalog.public.read', 'checkout.execute', 'orders.self.read', 'entitlements.self.read', 'downloads.request', 'catalog.products.view-own', 'engagement.reviews.moderate-self'],
  creator: ['creator.self.read', 'catalog.products.view-own', 'assets.upload', 'finance.payouts.request'],
  moderator: ['moderation.products.decide', 'moderation.products.suspend', 'engagement.reviews.moderate', 'catalog.taxonomy.manage', 'analytics.read'],
  finance: ['finance.ledger.read', 'finance.payouts.approve', 'finance.refunds.process', 'orders.any.read'],
  admin: ['*']
};

var PERSONAS = {
  visitor:  { label: 'Visitor',    groups: [] },
  buyer:    { label: 'Buyer',      groups: ['buyer'] },
  creator:  { label: 'Creator',    groups: ['buyer', 'creator'] },
  moderator:{ label: 'Moderator',  groups: ['buyer', 'moderator'] },
  finance:  { label: 'Finance',    groups: ['finance'] },
  admin:    { label: 'Admin',      groups: ['buyer', 'creator', 'moderator', 'finance', 'admin'] }
};

/* Taxonomy — TaxonomyDemoSeeder.php (repo, exact strings) */
var CATEGORIES = [
  { name: 'Serif', slug: 'serif' },
  { name: 'Sans Serif', slug: 'sans-serif' },
  { name: 'Display', slug: 'display' },
  { name: 'Script', slug: 'script' },
  { name: 'Monospace', slug: 'monospace' }
];
var TAGS = [
  { name: 'Variable', slug: 'variable' },
  { name: 'Multilingual', slug: 'multilingual' },
  { name: 'Display only', slug: 'display-only' }
];

/* License option dimensions — PRD §6.7 (desktop, webfont, app…).
   Names/prices are DEMO-INVENTED (license taxonomy = DEC-013 TBD). */
var LICENSE_TEMPLATES = [
  { id: 1, name: 'Desktop',  description: 'Demo terms — desktop use, unlimited personal installs (DEC-013 TBD)', multiplier: 1 },
  { id: 2, name: 'Webfont',  description: 'Demo terms — self-hosted webfont, 100k monthly page views (DEC-013 TBD)', multiplier: 1.5 },
  { id: 3, name: 'App / ePub', description: 'Demo terms — app embedding & publications, 1 title (DEC-013 TBD)', multiplier: 2 }
];

function styles(list) {
  return list.map(function (s, i) {
    var parts = s.split(' ');
    return { name: s, weight: parts[0] || '—', width: 'normal', slant: (parts[1] === 'Italic') ? 'italic' : 'upright', style: (parts[1] === 'Italic') ? 'italic' : 'normal', order: i + 1 };
  });
}

/* Font families — DEMO-INVENTED (foundry "Ghost Foundry" is the repo's
   own test-fixture vocabulary; the rest are fictional). */
var PRODUCTS = [
  {
    id: 101, slug: 'aksara-display', display_name: 'Aksara Display', family_name: 'Aksara', foundry: 'Ghost Foundry', creator_slug: 'ghost-foundry',
    category: 'display', classification: 'display', tags: ['variable', 'display-only'], status: 'published', version: 3, updated_at: '2026-12-18 09:12',
    price_minor: 8900, currency: 'USD', is_default: true,
    short_description: 'A confident high-contrast display family for headlines that need presence.',
    full_description: 'Aksara Display is a high-contrast display family built for editorial headlines, festival posters and brand moments. Sharp ink traps, generous caps and a tight aperture keep it sturdy from poster scale down to navigation labels.',
    design_story: 'Started as a lettering study of museum wayfinding in Jakarta, refined over two winters into a full variable family.',
    usage_notes: 'Best above 36px. For text sizes pair with Lentera Serif.',
    styles: styles(['Thin', 'Light', 'Regular', 'Medium', 'Bold', 'Black']),
    metadata: { classification: 'display', supported_languages: ['English', 'Indonesian', 'Malay'], supported_scripts: ['Latin'], opentype_features: ['ss01', 'ss02', 'liga', 'kern'], variable_axes: ['wght 100–900'], metadata_source: 'creator_input' },
    published_at: '2026-11-02', rating: 4.7, review_count: 18, sales: 214
  },
  {
    id: 102, slug: 'lentera-serif', display_name: 'Lentera Serif', family_name: 'Lentera', foundry: 'Studio Selat', creator_slug: 'studio-selat',
    category: 'serif', classification: 'serif', tags: ['multilingual'], status: 'published', version: 5, updated_at: '2026-12-21 16:40',
    price_minor: 12900, currency: 'USD',
    short_description: 'A warm editorial serif with generous curves and rock-solid text performance.',
    full_description: 'Lentera Serif is a text-first editorial family. Slightly flared terminals, open counters and a tall x-height make it dependable for long-form reading in print and on screen.',
    design_story: 'Commissioned for a literary magazine redesign; the text sizes came first, display cuts followed.',
    usage_notes: 'Optical sizes: text 9–14px, display 28px+.',
    styles: styles(['Book', 'Regular', 'Medium', 'Semibold', 'Bold']),
    metadata: { classification: 'serif', supported_languages: ['English', 'Indonesian', 'Malay', 'Dutch'], supported_scripts: ['Latin'], opentype_features: ['onum', 'liga', 'dlig', 'kern', 'smcp'], variable_axes: [], metadata_source: 'creator_input' },
    published_at: '2026-10-11', rating: 4.9, review_count: 41, sales: 388
  },
  {
    id: 103, slug: 'rasa-sans', display_name: 'Rasa Sans', family_name: 'Rasa', foundry: 'Nusantara Letters', creator_slug: 'nusantara-letters',
    category: 'sans-serif', classification: 'sans', tags: ['variable', 'multilingual'], status: 'published', version: 2, updated_at: '2026-12-08 11:05',
    price_minor: 4500, currency: 'USD',
    short_description: 'A neutral variable workhorse sans with eight weights and a friendly voice.',
    full_description: 'Rasa Sans covers the everyday needs of product teams: UI labels, documentation, dashboards. Eight weights in one variable file, with true italics planned.',
    design_story: 'Drawn as the house sans for a fintech, released to the public after the rebrand.',
    usage_notes: 'Great at 12–18px UI sizes; tabular figures enabled by default.',
    styles: styles(['Extralight', 'Light', 'Regular', 'Medium', 'Semibold', 'Bold', 'Extrabold', 'Black']),
    metadata: { classification: 'sans', supported_languages: ['English', 'Indonesian', 'Vietnamese'], supported_scripts: ['Latin', 'Latin Extended'], opentype_features: ['tnum', 'liga', 'kern', 'cv01'], variable_axes: ['wght 200–900'], metadata_source: 'creator_input' },
    published_at: '2026-09-27', rating: 4.6, review_count: 63, sales: 741
  },
  {
    id: 104, slug: 'gelombang-script', display_name: 'Gelombang Script', family_name: 'Gelombang', foundry: 'Kanaka Type', creator_slug: 'kanaka-type',
    category: 'script', classification: 'script', tags: [], status: 'published', version: 4, updated_at: '2026-12-15 08:30',
    price_minor: 5900, currency: 'USD',
    short_description: 'A flowing connected script with swash alternates for packaging and invitations.',
    full_description: 'Gelombang Script keeps a steady rhythm at display sizes, with 120 contextual alternates and underlining swashes tuned for luxury packaging.',
    design_story: 'Based on the founder\'s grandmother\'s handwriting in 1970s market ledgers.',
    usage_notes: 'Use above 24px; enable ss02 for the underlining swashes.',
    styles: styles(['Regular', 'Bold', 'Swash']),
    metadata: { classification: 'script', supported_languages: ['English', 'Indonesian'], supported_scripts: ['Latin'], opentype_features: ['calt', 'swsh', 'ss01', 'ss02', 'kern'], variable_axes: [], metadata_source: 'creator_input' },
    published_at: '2026-11-20', rating: 4.4, review_count: 12, sales: 96
  },
  {
    id: 105, slug: 'kata-mono', display_name: 'Kata Mono', family_name: 'Kata', foundry: 'Ghost Foundry', creator_slug: 'ghost-foundry',
    category: 'monospace', classification: 'mono', tags: ['multilingual'], status: 'published', version: 7, updated_at: '2026-12-24 19:55',
    price_minor: 3900, currency: 'USD',
    short_description: 'A code-first monospace with big apertures and crisp italics.',
    full_description: 'Kata Mono is designed for code editors and terminals: unambiguous zero, clear 1/l/I, generous spacing, and an italic that leans without breaking rhythm.',
    design_story: 'Five years of iteration on the studio\'s internal tooling font.',
    usage_notes: 'Ships with a ligature-free default; liga is opt-in.',
    styles: styles(['Light', 'Regular', 'Medium', 'Bold']),
    metadata: { classification: 'mono', supported_languages: ['English', 'Indonesian'], supported_scripts: ['Latin'], opentype_features: ['ss01', 'zero', 'kern'], variable_axes: [], metadata_source: 'creator_input' },
    published_at: '2026-08-14', rating: 4.8, review_count: 87, sales: 1204
  },
  {
    id: 106, slug: 'surya-display', display_name: 'Surya Display', family_name: 'Surya', foundry: 'Studio Selat', creator_slug: 'studio-selat',
    category: 'display', classification: 'display', tags: ['variable'], status: 'published', version: 1, updated_at: '2026-12-27 14:20',
    price_minor: 15900, currency: 'USD',
    short_description: 'Sun-warmed display caps with dramatic stroke contrast for fashion and culture.',
    full_description: 'Surya Display leans into extreme contrast: hairline horizontals, confident verticals, and a capital set built for magazine covers.',
    design_story: 'A love letter to 1970s record sleeves found in a Bandung flea market.',
    usage_notes: 'Headlines only — do not set below 48px.',
    styles: styles(['Light', 'Regular', 'Medium', 'Bold', 'Black', 'Black Italic', 'Outline']),
    metadata: { classification: 'display', supported_languages: ['English', 'Indonesian'], supported_scripts: ['Latin'], opentype_features: ['ss01', 'liga', 'kern'], variable_axes: ['wght 300–900'], metadata_source: 'creator_input' },
    published_at: '2026-12-27', rating: 4.5, review_count: 4, sales: 22
  },
  {
    id: 107, slug: 'merbau-serif', display_name: 'Merbau Serif', family_name: 'Merbau', foundry: 'Nusantara Letters', creator_slug: 'nusantara-letters',
    category: 'serif', classification: 'serif', tags: [], status: 'published', version: 2, updated_at: '2026-12-02 10:15',
    price_minor: 7900, currency: 'USD',
    short_description: 'A slab-tinged serif with timber-solid serifs and a calm voice.',
    full_description: 'Merbau Serif sits between a text serif and a slab: sturdy serifs, low contrast, honest terminals. Built for annual reports and cultural institutions.',
    design_story: 'Named after the merbau hardwood — dense, durable, darkens beautifully with age.',
    usage_notes: 'Excellent for financial print at 9–12px.',
    styles: styles(['Regular', 'Medium', 'Semibold', 'Bold']),
    metadata: { classification: 'serif', supported_languages: ['English', 'Indonesian'], supported_scripts: ['Latin'], opentype_features: ['onum', 'liga', 'kern'], variable_axes: [], metadata_source: 'creator_input' },
    published_at: '2026-10-30', rating: 4.3, review_count: 9, sales: 74
  },
  {
    id: 108, slug: 'angin-sans', display_name: 'Angin Sans', family_name: 'Angin', foundry: 'Kanaka Type', creator_slug: 'kanaka-type',
    category: 'sans-serif', classification: 'sans', tags: ['variable', 'multilingual'], status: 'published', version: 3, updated_at: '2026-12-19 13:48',
    price_minor: 4900, currency: 'USD',
    short_description: 'A breezy grotesque with open apertures — signage and wayfinding ready.',
    full_description: 'Angin Sans is drawn for distance: open counters, sturdy joints and a width axis that keeps legibility at small sizes and on reflective surfaces.',
    design_story: 'Tested for a year on airport signage mockups.',
    usage_notes: 'The width axis is at its best in environmental graphics.',
    styles: styles(['Light', 'Regular', 'Medium', 'Semibold', 'Bold', 'Condensed']),
    metadata: { classification: 'sans', supported_languages: ['English', 'Indonesian', 'Thai'], supported_scripts: ['Latin', 'Thai'], opentype_features: ['ss01', 'tnum', 'kern'], variable_axes: ['wght 300–700', 'wdth 75–100'], metadata_source: 'creator_input' },
    published_at: '2026-11-08', rating: 4.6, review_count: 27, sales: 311
  },
  {
    id: 109, slug: 'pena-script', display_name: 'Pena Script', family_name: 'Pena', foundry: 'Ghost Foundry', creator_slug: 'ghost-foundry',
    category: 'script', classification: 'handwriting', tags: [], status: 'published', version: 1, updated_at: '2026-12-05 09:03',
    price_minor: 3500, currency: 'USD',
    short_description: 'An honest ballpoint handwriting with everyday charm.',
    full_description: 'Pena Script captures the wobble of a real ballpoint pen — no calligraphic perfection, just warm, human writing for annotations and social graphics.',
    design_story: 'Scanned from a year of studio notebooks.',
    usage_notes: 'Pairs well with Rasa Sans for captions.',
    styles: styles(['Regular', 'Bold']),
    metadata: { classification: 'handwriting', supported_languages: ['English', 'Indonesian'], supported_scripts: ['Latin'], opentype_features: ['calt', 'kern'], variable_axes: [], metadata_source: 'creator_input' },
    published_at: '2026-12-05', rating: 4.2, review_count: 6, sales: 58
  },
  {
    id: 110, slug: 'cakrawala-sans', display_name: 'Cakrawala Sans', family_name: 'Cakrawala', foundry: 'Nusantara Letters', creator_slug: 'nusantara-letters',
    category: 'sans-serif', classification: 'sans', tags: ['variable', 'multilingual'], status: 'published', version: 6, updated_at: '2026-12-26 17:22',
    price_minor: 18900, currency: 'USD',
    short_description: 'The flagship variable sans — nine weights, three widths, 400+ languages.',
    full_description: 'Cakrawala Sans is Nusantara Letters\' flagship: a wide-ranging variable system covering 400+ Latin-script languages, with matching widths for editorial flexibility.',
    design_story: 'Six years in the making; the name means "horizon".',
    usage_notes: 'The complete variable file is one download.',
    styles: styles(['Thin', 'Extralight', 'Light', 'Regular', 'Medium', 'Semibold', 'Bold', 'Extrabold', 'Black']),
    metadata: { classification: 'sans', supported_languages: ['English', 'Indonesian', 'Malay', 'Javanese (Latin)', 'Dutch', 'German'], supported_scripts: ['Latin', 'Latin Extended Additional'], opentype_features: ['ss01', 'ss02', 'tnum', 'onum', 'liga', 'kern'], variable_axes: ['wght 100–900', 'wdth 70–100'], metadata_source: 'creator_input' },
    published_at: '2026-07-19', rating: 4.9, review_count: 132, sales: 1893
  },
  {
    id: 111, slug: 'delta-mono', display_name: 'Delta Mono', family_name: 'Delta', foundry: 'Studio Selat', creator_slug: 'studio-selat',
    category: 'monospace', classification: 'mono', tags: [], status: 'published', version: 2, updated_at: '2026-12-11 15:37',
    price_minor: 4200, currency: 'USD',
    short_description: 'A squared-off mono for data-dense interfaces and dashboards.',
    full_description: 'Delta Mono brings a squared voice to data tables and admin panels, with narrow figures that keep columns honest.',
    design_story: 'Built alongside an analytics product that needed calm numbers.',
    usage_notes: 'Default figure set is tabular lining.',
    styles: styles(['Regular', 'Medium', 'Bold']),
    metadata: { classification: 'mono', supported_languages: ['English', 'Indonesian'], supported_scripts: ['Latin'], opentype_features: ['tnum', 'zero', 'kern'], variable_axes: [], metadata_source: 'creator_input' },
    published_at: '2026-11-15', rating: 4.5, review_count: 15, sales: 142
  },
  {
    id: 112, slug: 'bayu-serif', display_name: 'Bayu Serif', family_name: 'Bayu', foundry: 'Kanaka Type', creator_slug: 'kanaka-type',
    category: 'serif', classification: 'serif', tags: ['variable'], status: 'submitted', version: 1, updated_at: '2026-12-29 21:10',
    price_minor: 6900, currency: 'USD',
    short_description: 'A wind-carved serif with asymmetric serifs — currently awaiting moderation.',
    full_description: 'Bayu Serif plays with asymmetry: serifs lean into the reading direction, giving long texts a gentle forward motion.',
    design_story: 'An experiment in "typographic wind" that survived its first critique.',
    usage_notes: 'Text sizes 10–16px.',
    styles: styles(['Regular', 'Medium', 'Semibold', 'Bold', 'Display']),
    metadata: { classification: 'serif', supported_languages: ['English', 'Indonesian'], supported_scripts: ['Latin'], opentype_features: ['liga', 'onum', 'kern'], variable_axes: ['wght 400–700'], metadata_source: 'creator_input' },
    published_at: null, rating: 0, review_count: 0, sales: 0
  },
  {
    id: 113, slug: 'senja-slab', display_name: 'Senja Slab', family_name: 'Senja', foundry: 'Studio Selat', creator_slug: 'studio-selat',
    category: 'serif', classification: 'serif', tags: [], status: 'draft', version: 1, updated_at: '2026-12-30 07:44',
    price_minor: 5500, currency: 'USD',
    short_description: 'A sunset-warm slab in progress — creator draft, never public (CAT-001).',
    full_description: 'Senja Slab is an early draft: soft slab serifs with rounded corners for approachable tech brands.',
    design_story: 'Two weeks old.',
    usage_notes: 'Draft — styles still changing.',
    styles: styles(['Regular', 'Bold']),
    metadata: { classification: 'serif', supported_languages: ['English'], supported_scripts: ['Latin'], opentype_features: ['kern'], variable_axes: [], metadata_source: 'creator_input' },
    published_at: null, rating: 0, review_count: 0, sales: 0
  }
];

/* Creator stores (public pages) */
var CREATORS = [
  { slug: 'ghost-foundry', name: 'Ghost Foundry', bio: 'Independent type studio working between Jakarta and Berlin. We draw display faces with strong opinions.', joined: '2026-08-02', products_count: 3, sales_total: 1466 },
  { slug: 'studio-selat', name: 'Studio Selat', bio: 'A two-person studio focused on editorial serif and data typography. Named after the strait that separates our desks.', joined: '2026-08-15', products_count: 3, sales_total: 268 },
  { slug: 'nusantara-letters', name: 'Nusantara Letters', bio: 'Building type systems for the Indonesian archipelago and beyond — multilingual by default.', joined: '2026-07-11', products_count: 3, sales_total: 2948 },
  { slug: 'kanaka-type', name: 'Kanaka Type', bio: 'Script, sans and everything with a pulse. Wayfinding nerdery since 2019.', joined: '2026-09-03', products_count: 3, sales_total: 465 }
];

/* Curated collections (admin-managed in the real app) */
var COLLECTIONS = [
  { slug: 'editorial-picks', name: 'Editorial picks', description: 'Long-form reading faces chosen by the FontMarket editors.', items: ['lentera-serif', 'merbau-serif', 'cakrawala-sans'] },
  { slug: 'code-craft', name: 'Code & craft', description: 'Monospaces made for editors, terminals and dashboards.', items: ['kata-mono', 'delta-mono'] },
  { slug: 'big-statements', name: 'Big statements', description: 'Display families that carry a headline alone.', items: ['aksara-display', 'surya-display'] }
];

/* Reviews (verified purchases only — ENG-001..004) */
var REVIEWS = {
  'lentera-serif': [
    { id: 1, author: 'nadia@readers.demo', rating: 5, title: 'Carried a 400-page issue', body: 'Set an entire literary issue in Book — even footnotes stayed comfortable at 8.5pt.', created_at: '2026-11-30', verified: true, status: 'published' },
    { id: 2, author: 'tomi@studio.demo', rating: 5, title: 'The smcp is gorgeous', body: 'Small caps and oldstyle figures are worth the price alone.', created_at: '2026-12-12', verified: true, status: 'published' }
  ],
  'kata-mono': [
    { id: 3, author: 'dev@terminal.demo', rating: 5, title: 'Zero confusion', body: 'The slashed-zero option saved my team hours of bug triage.', created_at: '2026-11-19', verified: true, status: 'published' },
    { id: 4, author: 'sam@ux.demo', rating: 4, title: 'Great, want more widths', body: 'Would love a condensed cut for split panes.', created_at: '2026-12-02', verified: true, status: 'published' }
  ],
  'aksara-display': [
    { id: 5, author: 'poster@festival.demo', rating: 5, title: 'Poster-ready', body: 'Printed at 2 meters tall and the ink traps still sang.', created_at: '2026-11-05', verified: true, status: 'published' }
  ],
  'rasa-sans': [
    { id: 6, author: 'pm@fintech.demo', rating: 4, title: 'Our new house sans', body: 'Tabular defaults made our dashboards calmer overnight.', created_at: '2026-10-15', verified: true, status: 'published' }
  ]
};

/* Buyer history — seeded so Library/Orders are alive on first visit */
var SEEDED_ORDERS = [
  {
    number: 'FM-2026-0342', status: 'paid', created_at: '2026-12-14 10:22', currency: 'USD',
    items: [
      { slug: 'kata-mono', display_name: 'Kata Mono', license: 'Desktop', unit_price_minor: 3900, quantity: 1 },
      { slug: 'rasa-sans', display_name: 'Rasa Sans', license: 'Webfont', unit_price_minor: 6750, quantity: 1 }
    ],
    subtotal_minor: 10650, discount_minor: 0, fee_minor: 0, tax_minor: 0, total_minor: 10650
  },
  {
    number: 'FM-2026-0351', status: 'pending_payment', created_at: '2026-12-29 18:47', currency: 'USD',
    items: [
      { slug: 'lentera-serif', display_name: 'Lentera Serif', license: 'Desktop', unit_price_minor: 12900, quantity: 1 }
    ],
    subtotal_minor: 12900, discount_minor: 0, fee_minor: 0, tax_minor: 0, total_minor: 12900
  }
];

var SEEDED_ENTITLEMENTS = [
  { id: 501, product_slug: 'kata-mono', display_name: 'Kata Mono', order_number: 'FM-2026-0342', license: 'Desktop', status: 'active', granted_at: '2026-12-14 10:23', downloads_used: 2, asset_version: 'v7' },
  { id: 502, product_slug: 'rasa-sans', display_name: 'Rasa Sans', license: 'Webfont', order_number: 'FM-2026-0342', status: 'active', granted_at: '2026-12-14 10:23', downloads_used: 0, asset_version: 'v2' }
];

/* Double-entry style ledger rows (FIN — ADR-0010 minor units) */
var SEEDED_LEDGER = [
  { id: 1, ts: '2026-12-14 10:23', currency: 'USD', kind: 'order.gross', order: 'FM-2026-0342', debit: 'Platform wallet', credit: 'Buyer payment', amount_minor: 10650 },
  { id: 2, ts: '2026-12-14 10:23', currency: 'USD', kind: 'order.commission', order: 'FM-2026-0342', debit: 'Platform revenue', credit: 'Platform wallet', amount_minor: 0 },
  { id: 3, ts: '2026-12-14 10:23', currency: 'USD', kind: 'order.payable', order: 'FM-2026-0342', debit: 'Creator payable (Ghost Foundry / Nusantara Letters)', credit: 'Platform wallet', amount_minor: 10650 }
];

/* Coupons (Promotion module) */
var SEEDED_COUPONS = [
  { id: 1, code: 'WELCOME10', kind: 'percent', value: 10, max_redemptions: 500, redemptions: 137, active: true, expires_at: '2027-01-31' },
  { id: 2, code: 'TYPEFEST25', kind: 'percent', value: 25, max_redemptions: 100, redemptions: 100, active: false, expires_at: '2026-12-01' }
];

/* Creator applications queue (CRT-001/002) */
var SEEDED_CREATOR_APPS = [
  { id: 1, user_email: 'ratna@letterlab.demo', store_name: 'Letter Lab', motivation: 'Type designer from Surabaya, 3 retail families ready to publish.', status: 'pending', submitted_at: '2026-12-28 11:20' },
  { id: 2, user_email: 'arif@signpaint.demo', store_name: 'Sign Paint Co', motivation: 'Sign painting studio digitising our brush alphabets.', status: 'pending', submitted_at: '2026-12-30 08:02' }
];

/* Payout requests (FIN — payout policy DEC-011 TBD) */
var SEEDED_PAYOUTS = [
  { id: 1, creator: 'Ghost Foundry', amount_minor: 24000, currency: 'USD', status: 'pending', requested_at: '2026-12-29 09:15' },
  { id: 2, creator: 'Nusantara Letters', amount_minor: 185000, currency: 'USD', status: 'processed', requested_at: '2026-12-20 14:30', processed_at: '2026-12-22 10:05' }
];

/* Users monitor rows */
var SEEDED_USERS = [
  { id: 2, email: 'nadia@readers.demo', groups: ['buyer'], joined: '2026-10-02', orders: 4 },
  { id: 3, email: 'tomi@studio.demo', groups: ['buyer'], joined: '2026-11-11', orders: 1 },
  { id: 4, email: 'hello@ghostfoundry.demo', groups: ['buyer', 'creator'], joined: '2026-08-02', orders: 2 },
  { id: 5, email: 'studio@selat.demo', groups: ['buyer', 'creator'], joined: '2026-08-15', orders: 1 },
  { id: 6, email: 'type@nusantara.demo', groups: ['buyer', 'creator'], joined: '2026-07-11', orders: 6 },
  { id: 7, email: 'hi@kanakatype.demo', groups: ['buyer', 'creator'], joined: '2026-09-03', orders: 0 },
  { id: 8, email: 'mod@fontmarket.demo', groups: ['buyer', 'moderator'], joined: '2026-07-01', orders: 0 },
  { id: 9, email: 'finance@fontmarket.demo', groups: ['finance'], joined: '2026-07-01', orders: 0 }
];

/* Audit log seed + live append (Admin & Audit module) */
var SEEDED_AUDIT = [
  { id: 1, ts: '2026-12-29 21:10', actor: 'hello@ghostfoundry.demo', action: 'catalog.product.submitted', target: 'Bayu Serif #112', detail: 'submitted → under moderation queue' },
  { id: 2, ts: '2026-12-30 07:44', actor: 'studio@selat.demo', action: 'catalog.product.draft_saved', target: 'Senja Slab #113', detail: 'v1 created' },
  { id: 3, ts: '2026-12-29 09:15', actor: 'hello@ghostfoundry.demo', action: 'finance.payout.requested', target: 'Payout #1', detail: 'USD 240.00' }
];

/* Analytics counters (§6.12 — specimen beacon + search analytics) */
var SEEDED_ANALYTICS = {
  events: {
    'catalog.product_viewed': 4811, 'catalog.specimen_interacted': 1902, 'search.performed': 2240,
    'cart.item_added': 742, 'checkout.session_started': 310, 'order.paid': 289,
    'library.download_granted': 406, 'wishlist.item_added': 188
  },
  searches: { 'serif': 412, 'mono': 388, 'variable': 301, 'display': 266, 'script': 190, 'rasa': 88 },
  funnel: { viewed: 4811, interacted: 1902, added: 742, checkout: 310, paid: 289 },
  last14: [182, 214, 198, 240, 256, 243, 268, 290, 276, 301, 322, 318, 341, 358]
};

/* Runtime marketplace settings — SettingsCatalog.php defaults (repo) */
var SETTINGS = {
  siteName: 'FontMarket',              /* DEC-001 TBD */
  platformFeePercent: null,            /* null = fee OFF (DEC-010 TBD) */
  downloadAttemptLimit: 0,             /* 0 = uncapped */
  downloadUrlTtlSeconds: 300,          /* bounds 30–3600 */
  activePaymentProviders: ['fake'],    /* DEC-006 closed → PayPal (ADR-0021); sandbox demo uses the fake provider */
  maintenanceMode: false,
  defaultCurrency: 'USD'               /* DEC-008 TBD; allow-list IDR/USD */
};

/* Wishlists */
var SEEDED_WISHLISTS = [
  { id: 1, name: 'Studio shortlist', visibility: 'private', items: ['surya-display', 'cakrawala-sans'] },
  { id: 2, name: 'Gift ideas', visibility: 'public', items: ['gelombang-script'] }
];
