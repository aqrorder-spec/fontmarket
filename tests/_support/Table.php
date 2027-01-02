<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * Prefix-correct, cache-free table existence probe for the shared SQLite
 * test database.
 *
 * The framework's BaseConnection::tableExists() has two failure modes in a
 * single phpunit process that stages tables dynamically:
 *  - cached=true applies the db_ prefix correctly, but listTables() caches
 *    per connection and Forge does NOT invalidate it, so freshly
 *    created/dropped tables are invisible (guards flip the wrong way);
 *  - cached=false queries sqlite_master with the UN-prefixed name, so every
 *    check is blind while DBPrefix='db_' is set (guards always see "false").
 *
 * This helper asks sqlite_master directly for the PREFIXED table name: fresh
 * on every call and prefix-correct. The test lane is always SQLite, so the
 * sqlite_master probe is sufficient (and self-documenting).
 */
final class Table
{
    public static function exists(string $table): bool
    {
        $db     = db();
        $actual = $db->DBPrefix . $table;

        $row = $db
            ->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name = ?", [$actual])
            ->getRowArray();

        return $row !== null;
    }

    /**
     * FK-safe, child-first ROW cleanup over the shared persistent schema.
     *
     * The shared-lane design NEVER drops tables mid-suite (a DDL drop with
     * foreign_keys=ON aborts partway when other tables still reference it,
     * leaving half-dropped schemas); regressAll() lanes clear ROWS in this
     * order instead. Users (Shield) and framework tables are never touched.
     */
    public static function truncateMaster(): void
    {
        $db = db();

        // FK checks OFF during cleanup: a single missing child table would
        // otherwise fail every parent DELETE ("no such table: main.<child>")
        // and cascade tearDown errors across the rest of the suite.
        $db->query('PRAGMA foreign_keys = OFF');

        try {
                $tables = [
                // Shield auth child rows (users table itself is never
                // touched; these children accumulate otherwise and break
                // count-based assertions, e.g. auth_groups_users matching
                // "one buyer row" after earlier registrations).
                'auth_groups_users', 'auth_identities', 'auth_remember_tokens', 'auth_user_successes', 'auth_tokens',
                'auth_logins', 'auth_permissions_users', 'auth_token_logins', 'factories',
                // analytics / audit (no inbound FKs)
                'analytics_events', 'audit_logs',
                // identity / creator profile rows
                'user_profiles', 'identity_tokens', 'creator_profiles',
                // delivery children
                'download_events', 'download_grants',
                // ENG review evidence + queues (ADR-0026; children first)
                'review_reports', 'reviews',
                // ENG wishlist value rows (children first)
                'wishlist_items', 'wishlists',
                // order/license chain children
                'order_status_histories', 'entitlements', 'license_snapshots', 'order_items',
                // finance children
                'ledger_entries', 'finance_refund_allocation_creators', 'finance_refund_allocations',
                'payout_reconciliation_items',
                // payment children
                'refund_recovery_cases', 'refunds', 'payment_webhook_events', 'payment_transactions', 'payment_attempts',
                'payment_late_recoveries',
                'payout_transactions', 'payout_requests',
                // finance parents
                'ledger_transactions', 'ledger_accounts', 'creator_statements', 'commission_rules',
                // notification (template rows persist otherwise and break
                // listLatestVersions count assertions across tests)
                'notification_attempts', 'notification_templates', 'outbox_events',
                // queue package rows
                'queue_jobs', 'queue_jobs_failed',
                // MKT coupon ledger + rules (child of coupons + orders)
                'coupon_redemptions', 'coupons',
                // order parents
                'orders', 'checkout_sessions',
                // cart
                'cart_items', 'carts',
                // catalog children
                'product_tag_map', 'product_category_map', 'product_versions', 'product_assets',
                // CAT-009 collection map (child of collections + products)
                'collection_products',
                // asset chain children
                'asset_cleanup_jobs', 'asset_object_intents', 'asset_preview_derivatives', 'asset_scan_results', 'asset_upload_sessions', 'asset_versions', 'assets',
                // catalog parents
                'product_license_options', 'products', 'font_metadata', 'font_styles',
                'font_families', 'tags', 'categories', 'license_templates',
                // CAT-009 collections parent
                'collections',
                // creator rows
                'creator_applications', 'creator_stores', 'creator_payout_profiles',
                // D05 content (child of users — FK RESTRICT)
                'articles',
            ];

            foreach ($tables as $table) {
                self::clear($table);
            }
        } finally {
            $db->query('PRAGMA foreign_keys = ON');
        }
    }

    /**
     * Raw row clear for ONE table (no Builder::truncate(): its SQLite DELETE
     * statement path has been unreliable on this lane). Autoincrement
     * counters reset so fixture rows can insert explicit ids again.
     */
    public static function clear(string $table): void
    {
        if (! self::exists($table)) {
            return;
        }

        $db     = db();
        $actual = $db->DBPrefix . $table;

        $db->query('DELETE FROM ' . $db->protectIdentifiers($actual));
        $db->query('DELETE FROM sqlite_sequence WHERE name = ?', [$actual]);
    }
}
