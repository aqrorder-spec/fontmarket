# PLAN — FontMarket Demo Dev Live Website (DEMO-LIVE-01)

**Date:** 2026-12-30 · **Spec:** DEMO-LIVE-01-SPEC.md · **Status:** IN PROGRESS

## Task breakdown

| # | Task | Output | Status |
|---|------|--------|--------|
| 1 | REA mapping: clone repo, struktur modul, views, routes, JS/CSS | pemahaman + catatan REA | ✅ done |
| 2 | Inventaris routes + seeder + branding (agent A) | route map + seed strings | ⏳ agent |
| 3 | Audit PK/FK migrations + status enums (agent B) | PK/FK audit note | ⏳ agent |
| 4 | SPEC + PLAN (pipeline superpowers) | docs/ | ✅ done |
| 5 | Build demo statis interaktif (SPA hash-router, 1 file) | demo/fontmarket-demo.html | ⏳ |
| 6 | Local render check + smoke route (agent-browser) | screenshot + fixes | ⏳ |
| 7 | VLM visual audit vs design tokens repo | catatan audit | ⏳ |
| 8 | Scale/measurement test (ukuran file, jumlah node, load) | catatan | ⏳ |
| 9 | Deploy via zcode-site (stage, check, deploy) | live URL | ⏳ |
| 10 | SDD_LEDGER entry + REA-MAP final + memory | docs/ + memory | ⏳ |
| 11 | Push branch demo/live-site (PAT user) — saat batch selesai | branch di GitHub | ⏳ |

## Arsitektur demo

```
demo/fontmarket-demo.html   ← satu file statis (CSS + JS inline)
  Router:    hash-based (#/catalog/products, #/cart, #/admin/...)
  State:     JS object (cart, session demo, order flow) + localStorage opsional
  Data:      DEMO_DATA const (fonts, foundries, categories, licenses,
             orders, ledger, moderation queue, audit rows)
  Renderer:  template-literal views per route, esc() helper (anti-XSS
             discipline sama dengan repo)
  Specimen:  port resources/js/specimen.js (text/size/leading/align)
```

## Risk & mitigasi

| Risiko | Mitigasi |
|---|---|
| Runtime demo tanpa PHP | Demo statis; README demo menjelaskan arsitektur nyata |
| Istilah/status meleset dari repo | Vocab diambil persis dari views + PRD + audit agent |
| File terlalu besar/bloat | Budget < 400KB; tanpa framework; chart admin = inline SVG |
| Terlihat seperti produksi nyata | Banner DEMO permanen + halaman "About this demo" |

## Definition of done (batch)

- [ ] Semua route demo render tanpa error JS (console bersih)
- [ ] Specimen interaktif bekerja (text/size/leading/align)
- [ ] Add-to-cart → checkout → order paid → library → download flow jalan
- [ ] Moderation flow (pickup → approve/reject) jalan di admin demo
- [ ] `zcode-site check` live; deploy sukses; URL menjawab 200
- [ ] Docs lengkap (SPEC/PLAN/SDD/REA/PK-FK note) + memory tersimpan
- [ ] Branch `demo/live-site` ter-push dengan PAT
