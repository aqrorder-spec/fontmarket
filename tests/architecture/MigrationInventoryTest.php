<?php

declare(strict_types=1);

namespace Tests\Architecture;

use Common\Migrations\MigrationInventory;
use Tests\Support\TestCase;

/**
 * ERN-3 inventory gate (PRD §29.3): every discoverable migration file —
 * app, module and vendor alike — must carry a six-digit HHMMSS filename
 * matching the locked MigrationRunner regex, consistent namespace/class
 * versus its PSR-4 path, and no duplicate versions or classes.
 *
 * Runs the SAME validator the CI `spark migrations:gate inventory` step
 * runs (Common\Migrations\MigrationInventory over the runner's discovery
 * set), so an invalid file fails BOTH this suite and the CI gate.
 *
 * @covers PRD §29.3 / §29.6 MIG-NAME-01 MIG-NAME-02 MIG-DISC-01 MIG-DISC-02
 */
final class MigrationInventoryTest extends TestCase
{
    public function testAllDiscoveredMigrationsPassInventoryValidation(): void
    {
        $violations = MigrationInventory::validate();

        self::assertSame(
            [],
            $violations,
            "Migration inventory violations (PRD §29.3):\n" . implode("\n", $violations),
        );
    }

    public function testInventoryCoversVendorAndModuleMigrations(): void
    {
        $entries   = MigrationInventory::entries();
        $inventory = [];

        foreach ($entries as $entry) {
            $inventory[$entry['namespace']] = ($inventory[$entry['namespace']] ?? 0) + 1;
        }

        // The production discovery set: 7 vendor migrations (Shield 1 +
        // Settings 3 + Queue 3) and 39 module migrations across 17 module
        // namespaces (Search owns no tables and ships no migrations;
        // Settings joined with the MOM-02 marketplace operating-mode
        // tables; Promotion joined with the MKT coupon batch; the
        // session-18 provider_reference column addition joined under
        // Modules\Payment, as did the session-19 settlement invariants
        // migration; Engagement joined with the ADR-0026 batch —
        // reviews, wishlists(+items), review_reports; ADR-0028 added the
        // finance idempotency anchors + payment provider namespacing +
        // missing foreign keys migrations; wave-3 PAY-002 added the
        // refunds provider namespacing; the financial P0 wave added
        // payment_late_recoveries and the ledger_entries.direction
        // widening; P1-RF-01 added the finance refund allocation
        // anchor tables; the P1-RF-02 follow-up added the refund retry/recovery
        // metadata migration).
        self::assertSame(7, $inventory['CodeIgniter\Shield'] + $inventory['CodeIgniter\Settings'] + $inventory['CodeIgniter\Queue']);
        self::assertGreaterThan(
            0,
            array_sum(array_intersect_key($inventory, array_flip($this->moduleNamespaces()))),
            'Module migrations must be discoverable (PSR-4 registration).',
        );

        $moduleFiles = 0;

        foreach ($this->moduleNamespaces() as $ns) {
            $moduleFiles += $inventory[$ns] ?? 0;
        }

        self::assertSame(47, $moduleFiles, 'The 47 module migrations must all be discovered (46 + the D05-BUILD-01 content articles table).');
    }

    public function testNoFourDigitTimestampFilenamesAnywhere(): void
    {
        // MIG-NAME-02: HHMM (four-digit) filenames must not exist in ANY
        // discoverable migrations directory — the runner regex would skip
        // them silently.
        $fourDigit = [];

        foreach (MigrationInventory::entries() as $entry) {
            $filename = basename($entry['file']);

            if (preg_match('/\A\d{4}[-_]?\d{2}[-_]?\d{2}[-_]?\d{4}_/', $filename) === 1) {
                $fourDigit[] = $entry['file'];
            }
        }

        self::assertSame([], $fourDigit, 'Four-digit HHMM migration filenames banned (PRD §29.1): ' . implode(', ', $fourDigit));
    }

    /**
     * @return list<string>
     */
    private function moduleNamespaces(): array
    {
        return [
            'Modules\Identity', 'Modules\Creator', 'Modules\License', 'Modules\Catalog',
            'Modules\Asset', 'Modules\Cart', 'Modules\Checkout', 'Modules\Order',
            'Modules\Payment', 'Modules\Delivery', 'Modules\Finance', 'Modules\Notification',
            'Modules\Analytics', 'Modules\Promotion', 'Modules\Engagement', 'Modules\Admin',
            'Modules\Settings',  // MOM-02: the marketplace operating-mode tables (4 tables, 1 file)
            'Modules\Localization',  // D06-BUILD-01: the fx_rate_snapshots table (1 file)
            'Modules\Content',  // D05-BUILD-01: the articles table (1 file)
        ];
    }
}
