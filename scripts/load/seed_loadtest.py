#!/usr/bin/env python3
"""Seed the FontMarket load-test SQLite database (RUNBOOK: LOAD_TESTING).

Deterministic staging for the four k6-catalog.js surfaces:
  - 61 published products (display names carry "Serif" so the measured
    search lane `q=serif` has hits; one product keeps the canonical slug
    `example-font` the scaffold probes)
  - license templates + per-product default options (prices)
  - taxonomy maps (every product shares category/tag 1 — the related
    fonts lane derives siblings from the shared signals)
  - font families/styles + 2 visible collections
Run AFTER `php spark migrate --all` on the loadtest.sqlite database.
"""
import sqlite3
import sys

DB = sys.argv[1] if len(sys.argv) > 1 else "writable/loadtest.sqlite"

conn = sqlite3.connect(DB)
conn.execute("PRAGMA foreign_keys = OFF")

NOW = "2026-12-21 12:00:00"

# 1. taxonomy
conn.execute("INSERT OR IGNORE INTO categories (slug, name, is_active, created_at, updated_at) VALUES ('sans','Sans',1,?,?)", (NOW, NOW))
conn.execute("INSERT OR IGNORE INTO tags (slug, name, is_active, created_at, updated_at) VALUES ('modern','Modern',1,?,?)", (NOW, NOW))

# 2. license templates
conn.execute(
    "INSERT OR IGNORE INTO license_templates (id, name, slug, description, desktop_limit, webfont_limit, app_limit, epub_limit, server_limit, broadcast_limit, is_active, created_at, updated_at) "
    "VALUES (1,'Desktop License','desktop','Desktop use',5,0,0,0,0,0,1,?,?)", (NOW, NOW))
conn.execute(
    "INSERT OR IGNORE INTO license_templates (id, name, slug, description, desktop_limit, webfont_limit, app_limit, epub_limit, server_limit, broadcast_limit, is_active, created_at, updated_at) "
    "VALUES (2,'Webfont License','webfont','Web use',0,10,0,0,0,0,1,?,?)", (NOW, NOW))

# 3. creator (products need a creator_id; a bare users row suffices for reads)
conn.execute("INSERT OR IGNORE INTO users (id, username, status, active, created_at, updated_at) VALUES (2,'loadtest-creator','active',1,?,?)", (NOW, NOW))

# 4. font families + styles
for i in range(61):
    conn.execute(
        "INSERT OR IGNORE INTO font_families (id, family_name, foundry, created_at, updated_at) VALUES (?, ?, 'Load Foundry', ?, ?)",
        (i + 1, f"Family {i:03d}", NOW, NOW))
    conn.execute(
        "INSERT OR IGNORE INTO font_styles (font_family_id, name, weight, width, slant, style, sort_order, created_at, updated_at) VALUES (?, 'Regular', 400, 100, 0, 'regular', 1, ?, ?)",
        (i + 1, NOW, NOW))

# 5. products: 60 volume products + example-font
slugs = [("example-font", "Load Test Serif Display", 4900)] + [
    (f"load-font-{i:03d}", f"Load Test Serif {i:02d}", 1900 + (i * 37) % 3100) for i in range(60)
]
for i, (slug, name, price) in enumerate(slugs, start=1):
    conn.execute(
        "INSERT OR IGNORE INTO products (creator_id, font_family_id, slug, display_name, short_description, full_description, design_story, usage_notes, price_amount_minor, currency, status, version, published_at, created_at, updated_at) "
        "VALUES (2, ?, ?, ?, 'Load test font', 'Long description for load staging.', 'Design story.', 'Usage notes.', ?, 'USD', 'published', 1, ?, ?, ?)",
        (i, slug, name, price, NOW, NOW, NOW))
    # default desktop option at the base price
    conn.execute(
        "INSERT OR IGNORE INTO product_license_options (product_id, license_template_id, price_override, is_default, is_active, created_at, updated_at) "
        "VALUES (?, 1, ?, 1, 1, ?, ?)",
        (i, price, NOW, NOW))
    conn.execute("INSERT OR IGNORE INTO product_license_options (product_id, license_template_id, price_override, is_default, is_active, created_at, updated_at) VALUES (?, 2, NULL, 0, 1, ?, ?)", (i, NOW, NOW))
    # shared taxonomy signals (related-fonts lane)
    conn.execute("INSERT OR IGNORE INTO product_category_map (product_id, category_id) VALUES (?, 1)", (i,))
    conn.execute("INSERT OR IGNORE INTO product_tag_map (product_id, tag_id) VALUES (?, 1)", (i,))

# 6. visible collections with mapped products
conn.execute("INSERT OR IGNORE INTO collections (id, slug, title, description, is_visible, created_at, updated_at) VALUES (1,'essentials','Load Essentials','Staged collection',1,?,?)", (NOW, NOW))
conn.execute("INSERT OR IGNORE INTO collections (id, slug, title, description, is_visible, created_at, updated_at) VALUES (2,'fresh','Load Fresh','Staged collection',1,?,?)", (NOW, NOW))
for i in range(1, 62):
    conn.execute("INSERT OR IGNORE INTO collection_products (collection_id, product_id, sort_order, created_at, updated_at) VALUES (1, ?, ?, ?, ?)", (i, i, NOW, NOW))
    if i <= 30:
        conn.execute("INSERT OR IGNORE INTO collection_products (collection_id, product_id, sort_order, created_at, updated_at) VALUES (2, ?, ?, ?, ?)", (i, i, NOW, NOW))

conn.commit()
conn.close()
print(f"seeded: {len(slugs)} products, 2 templates, 2 collections")
