<?php

declare(strict_types=1);

namespace Modules\Payment\Presentation\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Modules\Payment\Config\Services as PaymentServices;

/**
 * Payment reconciliation command (PAY-006, SHOULD): `spark
 * payment:reconcile`.
 *
 * Scans attempts in a confirmable state older than the reconcile window
 * with no verified transaction, asks the provider through the gateway's
 * status inquiry, and — when the provider answers 'succeeded' with
 * matching amounts — commits the webhook-equivalent state (verified
 * transaction + succeeded attempt + markPaid + payment.succeeded event
 * + 'payment.reconciled' audit row).
 *
 * Idempotent by design (verified transactions are skipped), so re-running
 * is always safe. Intended schedule: HOURLY — the owner wires
 * app/Config/Tasks.php at install time (this module deliberately does
 * NOT edit that shared file).
 *
 * CI4 BaseCommand surface ($group/$name/$description/$usage + run(array
 * $params)) is the stable 4.x public API; output goes through the
 * equally stable CodeIgniter\CLI\CLI facade (WAV-01: authoring-only
 * sandbox — compiled only at the owner install gate).
 *
 * @covers PAY-006
 */
final class ReconcilePaymentsCommand extends BaseCommand
{
    /** @var string */
    protected $group = 'payment';

    /** @var string */
    protected $name = 'payment:reconcile';

    /** @var string */
    protected $description = 'Reconcile payment attempts against provider status inquiries (idempotent; intended schedule: hourly).';

    /** @var list<string> */
    protected $usage = [
        'spark payment:reconcile',
    ];

    /**
     * @param array<string, mixed>|list<string> $params
     */
    public function run(array $params): void
    {
        $result = PaymentServices::reconcilePayments()->reconcile();

        // Session-19 (F-09) outcome semantics: `committed` counts only
        // settlements whose transaction commit was CONFIRMED — a rolled
        // back / refused / ambiguous settlement reports as failed and
        // colors the line yellow (never a green "synchronized" lie).
        CLI::write(sprintf(
            'Reconciliation: %d scanned, %d committed, %d already settled, %d unresolved, %d failed (window: %d seconds).',
            $result->scanned,
            $result->committed,
            $result->alreadySettled,
            $result->unresolved,
            $result->failed,
            \Modules\Payment\Config\PaymentRules::RECONCILE_WINDOW_SECONDS,
        ), $result->committed > 0 && $result->failed === 0 ? 'green' : 'yellow');
    }
}
