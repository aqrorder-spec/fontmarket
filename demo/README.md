# FontMarket — static interactive demo

A single-file (`fontmarket-demo.html`) interactive replica of the FontMarket
storefront, buyer account, creator dashboard and admin console.

- **Live:** https://fontmarket-demo-uv86.zai-ai.site
- **Source parts:** `01-head.html`, `02-data.js` … `08-boot.js` (concatenate in
  order to rebuild; or see the sandbox build script).
- Faithful to the repo: design tokens from `resources/css/app.css`, route
  structure, status machines, RBAC permission keys (`docs/permission-matrix.md`),
  settings keys (`modules/Settings/Config/SettingsCatalog.php`), taxonomy
  (`TaxonomyDemoSeeder`), specimen interaction (`resources/js/specimen.js`).
- Demo-only (deliberately): all fonts/foundries/prices/reviews/orders are
  invented (the repo seeds no business data — DEC-013); auth is a persona
  switcher; payments use the sandbox fake-provider concept; state is in-memory.

Batch documentation: `docs/demo/DEMO-LIVE-01-*.md` (SPEC, PLAN, SDD ledger with
verification evidence, REA map, PK/FK audit note).
