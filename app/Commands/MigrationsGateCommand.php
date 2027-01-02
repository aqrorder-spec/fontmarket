<?php

declare(strict_types=1);

namespace App\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Common\Migrations\MigrationInventory;
use RuntimeException;

/**
 * ERN-3 migration gate (PRD §29.3/§29.4): three fail-closed phases.
 *
 *   spark migrations:gate inventory  — validate every discoverable
 *       migration file: six-digit HHMMSS filename pattern (the locked
 *       MigrationRunner regex), namespace/class/filename consistency,
 *       duplicate version prefixes and classes across ALL namespaces.
 *       Files the runner would silently SKIP are reported as violations.
 *
 *   spark migrations:gate pre  — clean-DB assertion BEFORE migrate: the
 *       configured database group must contain no application tables
 *       (system metadata `migrations` is the only allowed leftover).
 *
 *   spark migrations:gate post — clean-DB build assertion AFTER
 *       `migrate --all`: full table manifest present (no missing/extra
 *       tables), FK + unique-constraint floors, and migration history
 *       exactly equals the inventory (no pending, no orphaned rows) —
 *       the `migrate:status` no-pending assertion, proven structurally.
 *
 * Each phase prints the evidence tables to the log (PRD §29.7) and FAILS
 * (non-zero exit) on any violation. CI runs inventory + pre before
 * `migrate --all` and post after it (see .github/workflows/ci.yml).
 */
final class MigrationsGateCommand extends BaseCommand
{
    protected $group       = 'Database';
    protected $name        = 'migrations:gate';
    protected $description = 'ERN-3 migration gate: inventory validator, clean-DB pre-check, and post-migrate schema/history assertions (PRD §29.3/§29.4).';
    /** @var list<string> */
    protected $usage = [
        'spark migrations:gate inventory',
        'spark migrations:gate pre',
        'spark migrations:gate post',
    ];

    /**
     * The full table manifest of the production `migrate --all` build
     * (MIG-CLEAN-02 evidence). Source: REA-MAP.md table ownership + vendor
     * tables (Shield auth tables and users, settings, queue) — mirrors the
     * once-migrated reference schema (71 tables incl. the `migrations`
     * history table itself; +`identity_tokens` since AUTH-002;
     * +`collections`/`collection_products` since CAT-009;
     * +`coupons`/`coupon_redemptions` since the MKT coupon batch;
     * +`reviews`/`wishlists`/`wishlist_items`/`review_reports` since ADR-0026;
     * +`finance_refund_allocations`/`finance_refund_allocation_creators`
     * since ADR-0032 / P1-RF-01; +`asset_preview_derivatives` since the S3-M06 preview-derivative batch).
     * The `factories` table of the stock framework example migration is
     * deliberately absent: it exists only on the testing lane
     * (Tests\Support namespace), never in production discovery.
     *
     * FK/unique counts are safety floors only (70 foreign keys / 40
     * unique indexes), not a per-table schema contract. The schema-contract
     * matrix checks module-owned columns and declared keys on both engines.
     */
    private const EXPECTED_TABLES = [
        // vendor: Shield auth
        'auth_groups_users', 'auth_identities', 'auth_logins',
        'auth_permissions_users', 'auth_remember_tokens', 'auth_token_logins',
        'users',
        // vendor: settings + queue
        'settings', 'queue_jobs', 'queue_jobs_failed',
        // runner metadata
        'migrations',
        // Identity / Creator
        'user_profiles', 'identity_tokens', 'creator_applications', 'creator_stores',
        'creator_payout_profiles', 'creator_profiles',
        // Catalog / License templates
        'font_families', 'font_styles', 'font_metadata', 'categories',
        'tags', 'products', 'product_versions', 'product_category_map',
        'product_tag_map', 'product_license_options', 'license_templates',
        'collections', 'collection_products',
        // Asset
        'assets', 'asset_versions', 'asset_upload_sessions',
        'asset_scan_results', 'product_assets',
        'asset_preview_derivatives',  // S3-M06 WOFF2 preview derivative ledger
        'asset_cleanup_jobs',  // S3-M09 durable cleanup retry ledger (FK-free evidence)
        'asset_object_intents',  // S3-M12 orphan-crash-window intent ledger (FK-free evidence)
        // Cart / Checkout / Order
        'carts', 'cart_items', 'checkout_sessions', 'orders',
        'order_items', 'order_status_histories',
        // Promotion (MKT coupon core)
        'coupons', 'coupon_redemptions',
        // Payment / refunds (incl. the P1-RF-02 follow-up recovery ledger)
        'payment_attempts', 'payment_transactions', 'payment_webhook_events',
        'refunds', 'payment_late_recoveries', 'refund_recovery_cases',
        // License snapshots / entitlements
        'license_snapshots', 'entitlements',
        // Delivery
        'download_grants', 'download_events',
        // Finance
        'ledger_accounts', 'ledger_transactions', 'ledger_entries',
        'commission_rules', 'creator_statements', 'payout_requests',
        'payout_transactions', 'payout_reconciliation_items',
        // Finance cumulative refund allocation anchor (ADR-0032 / P1-RF-01)
        'finance_refund_allocations', 'finance_refund_allocation_creators',
        // Notification
        'outbox_events', 'notification_templates', 'notification_attempts',
        // Engagement (ADR-0026)
        'reviews', 'wishlists', 'wishlist_items', 'review_reports',
        // Analytics / Admin
        'analytics_events', 'audit_logs',
        // Settings — the marketplace operating-mode spine (MOM-02: 4
        // additive tables; 3 RESTRICT FKs to marketplace_settings.id)
        'marketplace_settings', 'marketplace_setting_versions',
        'marketplace_capability_overrides', 'marketplace_mode_transitions',
        // Localization — D06-BUILD-01 (LOC-001: the append-only FX
        // snapshot ledger; 1 RESTRICT FK to users.id)
        'fx_rate_snapshots',
        // Content — D05-BUILD-01 (CNT-001/CNT-002: the articles table;
        // 1 RESTRICT FK to users.id)
        'articles',
    ];

    private const MIN_FOREIGN_KEYS = 75;
    private const MIN_UNIQUE_INDEXES = 40;

    /**
     * @param array<int|string, string|null> $params
     */
    public function run(array $params): void
    {
        $phase = (string) ($params[0] ?? 'inventory');

        switch ($phase) {
            case 'inventory':
                $this->inventory();
                break;

            case 'pre':
                $this->pre();
                break;

            case 'post':
                $this->post();
                break;

            default:
                throw new RuntimeException(
                    sprintf('Unknown phase "%s". Usage: spark migrations:gate [inventory|pre|post]', $phase),
                );
        }
    }

    private function inventory(): void
    {
        $entries = MigrationInventory::entries();
        $byNamespace = [];

        foreach ($entries as $entry) {
            $byNamespace[$entry['namespace']] = ($byNamespace[$entry['namespace']] ?? 0) + 1;
        }

        ksort($byNamespace);

        CLI::write(sprintf('Migration inventory: %d file(s) across %d namespace(s).', count($entries), count($byNamespace)), 'dark_gray');

        foreach ($byNamespace as $namespace => $count) {
            CLI::write(sprintf('  %-40s %d', $namespace, $count), 'dark_gray');
        }

        $violations = MigrationInventory::validate();

        if ($violations !== []) {
            CLI::error(sprintf('MIG-NAME/MIG-DISC violations (%d):', count($violations)));

            foreach ($violations as $violation) {
                CLI::error('  ' . $violation);
            }

            throw new RuntimeException(sprintf('migrations:gate inventory FAILED — %d violation(s) (PRD §29.3).', count($violations)));
        }

        CLI::write('migrations:gate inventory PASSED — all filenames, classes and namespaces valid, no duplicates.', 'green');
    }

    private function pre(): void
    {
        $db      = \Config\Database::connect();
        $tables  = $this->actualTables($db);
        $allowed = ['migrations'];

        CLI::write(sprintf('Clean-DB pre-check: database "%s" currently holds %d table(s).', $db->getDatabase(), count($tables)), 'dark_gray');

        $unexpected = array_values(array_diff($tables, $allowed));

        if ($unexpected !== []) {
            CLI::error('  unexpected pre-existing tables: ' . implode(', ', $unexpected));

            throw new RuntimeException(
                'migrations:gate pre FAILED — the database is not clean '
                . '(application tables exist before migrate; MIG-CLEAN-01 requires a disposable, clean database).',
            );
        }

        CLI::write('migrations:gate pre PASSED — database is clean (no application tables).', 'green');
    }

    private function post(): void
    {
        $db     = \Config\Database::connect();
        $tables = $this->actualTables($db);

        // MIG-CLEAN-02: full table manifest.
        $missing = array_values(array_diff(self::EXPECTED_TABLES, $tables));
        $extra   = array_values(array_diff($tables, self::EXPECTED_TABLES));

        if ($missing !== []) {
            CLI::error('  missing tables: ' . implode(', ', $missing));
        }

        if ($extra !== []) {
            CLI::error('  unexpected tables: ' . implode(', ', $extra));
        }

        if ($missing !== [] || $extra !== []) {
            throw new RuntimeException(sprintf(
                'migrations:gate post FAILED — table manifest mismatch (missing %d, extra %d; MIG-CLEAN-02).',
                count($missing),
                count($extra),
            ));
        }

        // Constraint floors: FK + unique indexes (MIG-CLEAN-02 evidence).
        $foreignKeys = $this->countForeignKeys($db);
        $unique      = $this->countUniqueIndexes($db);

        CLI::write(sprintf('Schema: %d table(s), %d foreign key(s), %d unique index(es).', count($tables), $foreignKeys, $unique), 'dark_gray');

        if ($foreignKeys < self::MIN_FOREIGN_KEYS) {
            throw new RuntimeException(sprintf(
                'migrations:gate post FAILED — FK count %d below floor %d (MIG-CLEAN-02).',
                $foreignKeys,
                self::MIN_FOREIGN_KEYS,
            ));
        }

        if ($unique < self::MIN_UNIQUE_INDEXES) {
            throw new RuntimeException(sprintf(
                'migrations:gate post FAILED — unique-index count %d below floor %d (MIG-CLEAN-02).',
                $unique,
                self::MIN_UNIQUE_INDEXES,
            ));
        }

        // MIG-CLEAN-03: history equals inventory (no pending, no orphans).
        // History rows store the FULL FQCN in `class` and the discovery
        // PSR-4 root in `namespace` (runner semantics).
        $historyRows = $db->table('migrations')->orderBy('version', 'ASC')->get()->getResultArray();
        $history     = [];

        foreach ($historyRows as $row) {
            $history[(string) $row['class']] = (string) $row['version'];
        }

        $inventory = [];

        foreach (MigrationInventory::entries() as $entry) {
            if ($entry['version'] === '') {
                continue;
            }

            $inventory[$entry['fqcn']] = $entry['version'];
        }

        $pending = array_diff_key($inventory, $history);
        $orphaned = array_diff_key($history, $inventory);

        CLI::write(sprintf('History: %d row(s) vs %d inventory file(s).', count($history), count($inventory)), 'dark_gray');

        if ($pending !== []) {
            CLI::error('  pending (files never run): ' . implode(', ', array_keys($pending)));
        }

        if ($orphaned !== []) {
            CLI::error('  orphaned (history without a file): ' . implode(', ', array_keys($orphaned)));
        }

        if ($pending !== [] || $orphaned !== []) {
            throw new RuntimeException(sprintf(
                'migrations:gate post FAILED — migration history does not equal the inventory (pending %d, orphaned %d; MIG-CLEAN-03/MIG-DISC-04).',
                count($pending),
                count($orphaned),
            ));
        }

        // Version drift inside matched rows (same class, different file version).
        $versionDrift = [];

        foreach ($inventory as $fqcn => $version) {
            if (isset($history[$fqcn]) && $history[$fqcn] !== $version) {
                $versionDrift[] = sprintf('%s: history %s vs file %s', $fqcn, $history[$fqcn], $version);
            }
        }

        if ($versionDrift !== []) {
            CLI::error('  version drift: ' . implode('; ', $versionDrift));

            throw new RuntimeException('migrations:gate post FAILED — migration version drift between history and files (MIG-SAFE-01).');
        }

        CLI::write('migrations:gate post PASSED — full manifest present, constraints met, no pending migrations, history equals inventory.', 'green');
    }

    /**
     * Actual table names, DBPrefix-stripped and sorted.
     *
     * @return list<string>
     */
    private function actualTables(\CodeIgniter\Database\BaseConnection $db): array
    {
        $prefix = $db->DBPrefix;
        $tables = [];

        foreach ($db->listTables() as $table) {
            $tables[] = $prefix !== '' && str_starts_with($table, $prefix)
                ? substr($table, strlen($prefix))
                : $table;
        }

        sort($tables);

        return $tables;
    }

    private function countForeignKeys(\CodeIgniter\Database\BaseConnection $db): int
    {
        if ($db->DBDriver === 'MySQLi') {
            $row = $db->query(
                "SELECT COUNT(*) AS n FROM information_schema.TABLE_CONSTRAINTS
                 WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_TYPE = 'FOREIGN KEY'",
            )->getRowArray();

            return (int) ($row['n'] ?? 0);
        }

        if ($db->DBDriver === 'SQLite3') {
            $total = 0;

            foreach ($this->actualTables($db) as $table) {
                $total += count($db->query('PRAGMA foreign_key_list("' . $table . '")')->getResultArray());
            }

            return $total;
        }

        throw new RuntimeException(sprintf('migrations:gate post: unsupported driver "%s" for FK counting.', $db->DBDriver));
    }

    private function countUniqueIndexes(\CodeIgniter\Database\BaseConnection $db): int
    {
        if ($db->DBDriver === 'MySQLi') {
            $row = $db->query(
                "SELECT COUNT(DISTINCT TABLE_NAME, INDEX_NAME) AS n FROM information_schema.STATISTICS
                 WHERE TABLE_SCHEMA = DATABASE() AND NON_UNIQUE = 0",
            )->getRowArray();

            return (int) ($row['n'] ?? 0);
        }

        if ($db->DBDriver === 'SQLite3') {
            $total = 0;

            foreach ($this->actualTables($db) as $table) {
                foreach ($db->query('PRAGMA index_list("' . $table . '")')->getResultArray() as $index) {
                    if ((int) $index['unique'] === 1) {
                        $total++;
                    }
                }
            }

            return $total;
        }

        throw new RuntimeException(sprintf('migrations:gate post: unsupported driver "%s" for unique-index counting.', $db->DBDriver));
    }
}
