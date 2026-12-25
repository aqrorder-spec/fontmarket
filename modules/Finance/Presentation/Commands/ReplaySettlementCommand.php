<?php

declare(strict_types=1);

namespace Modules\Finance\Presentation\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Modules\Finance\Config\Services as FinanceServices;

/**
 * spark finance:replay-settlement {orderId} (FIN-001/002; FIN-CP02/F02):
 * re-runs the ledger settlement projection for ONE order — the manual
 * replay surface for an outbox row whose settlement execution failed
 * terminally ('failed' status + last_error after OUTBOX_MAX_ATTEMPTS
 * bounded retries) or was otherwise lost.
 *
 * Idempotent by construction (the audit's own replay contract): an
 * unknown order, a non-paid status, a held fail-closed outcome, or an
 * already-recorded settlement all answer 0 — never a second booking
 * (one settlement per (order_id, 'order_settlement'); the
 * ledger_transactions.source_key UNIQUE is the physical backstop).
 *
 * A PROJECTION repair, not a disposition: it re-runs the same
 * deterministic projection the event would have run — no operator
 * decision is captured, so no authorization gate applies (contrast
 * payment:resolve-refund, whose operator IS the disposition authority
 * and is gated per FIN-CP02/F06).
 *
 * @covers FIN-001 FIN-002
 */
final class ReplaySettlementCommand extends BaseCommand
{
    /** @var string */
    protected $group = 'finance';

    /** @var string */
    protected $name = 'finance:replay-settlement';

    /** @var string */
    protected $description = 'Replay the ledger settlement projection for one order (idempotent: unknown/non-paid/held/already-settled orders are no-ops).';

    /** @var list<string> */
    protected $usage = [
        'spark finance:replay-settlement <orderId>',
    ];

    /**
     * @param array<string, mixed>|list<string> $params
     */
    public function run(array $params)
    {
        $orderId = isset($params[0]) ? (int) $params[0] : 0;

        if ($orderId <= 0) {
            CLI::error('An orderId positional argument is required.');
            CLI::write('usage: spark finance:replay-settlement <orderId>', 'dark_gray');

            return 1;
        }

        $creators = FinanceServices::recordOrderSettlement()->handle($orderId);

        if ($creators > 0) {
            CLI::write(sprintf('finance:replay-settlement %d — settled %d creator(s).', $orderId, $creators), 'green');

            return 0;
        }

        CLI::write(
            sprintf(
                'finance:replay-settlement %d — no-op (unknown order, non-paid status, held fail-closed outcome, or an already-recorded settlement).',
                $orderId,
            ),
            'yellow',
        );

        return 0;
    }
}
