<?php

declare(strict_types=1);

namespace Modules\Payment\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Modules\Payment\Config\Services as PaymentServices;

/**
 * Late-payment recovery workflow (F-02, financial P0 wave): the
 * deterministic disposition surface for the durable recovery cases the
 * settlement lane creates when the provider captures money against an
 * ineligible (expired/cancelled) order.
 *
 *   spark payment:late-recovery               — list the OPEN cases
 *                                               (identity, order, attempt,
 *                                               amounts, provider txn,
 *                                               detected_at);
 *   spark payment:late-recovery <id> --note "..." --by <adminUserId>
 *                                            — resolve the case with the
 *                                              operator disposition (the
 *                                              refund/void/manual-review
 *                                              decision and its provider
 *                                              interaction are OPERATOR
 *                                              actions; the note is the
 *                                              audit-trail record).
 *
 * Resolution is one-way and idempotent (conditional single-writer write
 * inside one transaction — a repeated command never double-resolves).
 * The captured money was NEVER settled into the order/finance pipeline
 * (no order.paid, no payment.succeeded event, no finance settlement of
 * an expired order) — the resolution note is the accounting record of
 * what the operator did with the provider-held funds.
 *
 * @covers F-02
 */
final class LatePaymentRecoveryCommand extends BaseCommand
{
    /** @var string */
    protected $group = 'payment';

    /** @var string */
    protected $name = 'payment:late-recovery';

    /** @var string */
    protected $description = 'List/resolve late-payment recovery cases (captures against expired orders; F-02).';

    /** @var list<string> */
    protected $usage = [
        'spark payment:late-recovery',
        'spark payment:late-recovery 17 --note "refunded via provider console" --by 4',
    ];

    /**
     * @param list<string|null> $params
     */
    public function run(array $params)
    {
        $repo = PaymentServices::paymentLateRecoveryRepository();

        $recoveryId = isset($params[0]) ? (int) $params[0] : null;

        if ($recoveryId === null || $recoveryId <= 0) {
            $cases = $repo->listOpen(100);

            if ($cases === []) {
                CLI::write('payment:late-recovery — no open recovery cases.', 'dark_gray');

                return 0;
            }

            CLI::write(sprintf('payment:late-recovery — %d open case(s):', count($cases)));

            foreach ($cases as $case) {
                CLI::write(sprintf(
                    '  #%d order %d attempt %d: %d %s (provider %s, txn "%s"), detected %s',
                    (int) $case->id,
                    $case->orderId,
                    $case->attemptId,
                    $case->amountMinor,
                    $case->currency,
                    $case->provider,
                    $case->providerTxnId,
                    (string) $case->detectedAt,
                ));
            }

            return 0;
        }

        $note = (string) (CLI::getOption('note') ?? '');
        $by   = (int) (CLI::getOption('by') ?? 0);

        if ($note === '') {
            CLI::error('A resolution --note is required (the operator disposition is the audit record).');
            CLI::write('usage: spark payment:late-recovery <id> --note "..." --by <adminUserId>', 'dark_gray');

            return 1;
        }

        // PM6-REM-01 (PM-AUD-06 PM6-PAY-01): the resolution is a GATED
        // operator decision — the --by principal must hold
        // finance.refunds.process (the use case resolves it against the
        // real RBAC directory and refuses unknown/unprivileged operators
        // fail-closed with an audited refusal row).
        if ($by <= 0) {
            CLI::error('An operator --by <adminUserId> is required (the resolution is a gated operator decision — finance.refunds.process).');
            CLI::write('usage: spark payment:late-recovery <id> --note "..." --by <adminUserId>', 'dark_gray');

            return 1;
        }

        try {
            $resolved = PaymentServices::resolveLateRecovery()->resolve($recoveryId, $note, $by);
        } catch (\RuntimeException $refused) {
            CLI::error($refused->getMessage());

            return 1;
        }

        if (! $resolved) {
            CLI::write(sprintf('payment:late-recovery — case #%d was already resolved (or does not exist); no change.', $recoveryId), 'yellow');

            return 0;
        }

        CLI::write(sprintf('payment:late-recovery — case #%d resolved.', $recoveryId), 'green');

        return 0;
    }
}
