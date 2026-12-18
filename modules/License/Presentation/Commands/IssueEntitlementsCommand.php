<?php

declare(strict_types=1);

namespace Modules\License\Presentation\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Modules\License\Config\Services as LicenseServices;

/**
 * Manual entitlement issuance retry (LIC-003): `spark license:issue-entitlements {orderId}`.
 *
 * The 'order.paid' subscription (Config\Services::register) drives issuance
 * post-commit; when that handler degrades to a logged failure (transient
 * dependency outage, replayed event racing the Order module merge), this
 * command reconciles: issuance is idempotent by design (one entitlement
 * per order item, invariant 6) so re-running is always safe — already
 * issued orders report 0 and markFulfilled is skipped.
 *
 * CI4 BaseCommand surface ($group/$name/$description/$usage + run(array
 * $params)) is the stable 4.x public API; output goes through the equally
 * stable CodeIgniter\CLI\CLI facade (NEEDS_REVIEW only insofar as the
 * authoring sandbox has no vendor tree to compile-check against — WAV-01).
 *
 * @covers LIC-003
 */
final class IssueEntitlementsCommand extends BaseCommand
{
    /** @var string */
    protected $group = 'license';

    /** @var string */
    protected $name = 'license:issue-entitlements';

    /** @var string */
    protected $description = 'Issue buyer entitlements for one order (idempotent; safe retry for order.paid issuance failures).';

    /** @var list<string> */
    protected $usage = [
        'spark license:issue-entitlements <orderId>',
    ];

    /** @var list<array{string, string}> */
    protected $arguments = [
        'orderId' => 'Internal order id whose entitlements should be issued (skips already-issued items).',
    ];

    /**
     * @param array<string, mixed>|list<string> $params
     */
    public function run(array $params): void
    {
        $orderId = (int) ($params[0] ?? 0);

        if ($orderId <= 0) {
            CLI::error('Usage: ' . ($this->usage[0] ?? 'spark license:issue-entitlements <orderId>'));

            return;
        }

        $granted = LicenseServices::issueEntitlements()->issue($orderId);

        if ($granted > 0) {
            CLI::write(sprintf('Issued %d entitlement(s) for order #%d (order marked fulfilled).', $granted, $orderId), 'green');

            return;
        }

        CLI::write(sprintf('No new entitlements for order #%d (absent, not in an issuing state, or already issued — idempotent).', $orderId), 'yellow');
    }
}
