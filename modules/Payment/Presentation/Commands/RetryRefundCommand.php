<?php

declare(strict_types=1);

namespace Modules\Payment\Presentation\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Modules\Payment\Application\DTO\RetryRefundOutcome;
use Modules\Payment\Config\Services as PaymentServices;

/**
 * Same-operation refund retry command (P1-RF-02 follow-up — retry &
 * recovery; WP-8): `spark payment:retry-refund <refundRef>`.
 *
 * Retries the EXISTING operation only — the persisted reservation, the
 * exact provider capture/amount/currency/custom_id, and the
 * deterministic PayPal-Request-Id ("refund-" + refundRef). It NEVER
 * creates a refund row (a genuinely new refund is ProcessRefund's,
 * separately authorized surface) and never re-runs the cumulative cap
 * check as a new refund.
 *
 * Idempotent by construction: terminal operations answer the committed
 * view with ZERO provider I/O; a live retry lease answers typed
 * already-in-progress; the §3.2 state table owns the disposition.
 *
 * @covers PAY-007 P1-RF-02
 */
final class RetryRefundCommand extends BaseCommand
{
    /** @var string */
    protected $group = 'payment';

    /** @var string */
    protected $name = 'payment:retry-refund';

    /** @var string */
    protected $description = 'Retry the SAME existing refund operation by its refundRef (exact provider key replay / GET-recovery / manual case — never a new reservation).';

    /** @var list<string> */
    protected $usage = [
        'spark payment:retry-refund <refundRef>',
    ];

    /**
     * @param array<string, mixed>|list<string> $params
     */
    public function run(array $params)
    {
        $refundRef = isset($params[0]) ? trim((string) $params[0]) : '';

        if ($refundRef === '') {
            CLI::error('A refundRef positional argument is required.');
            CLI::write('usage: spark payment:retry-refund <refundRef>', 'dark_gray');

            return 1;
        }

        try {
            $outcome = PaymentServices::retryRefundOperation()->handle($refundRef);
        } catch (\Modules\Payment\Domain\Exceptions\GatewayUnavailable $unavailable) {
            CLI::write(sprintf(
                'payment:retry-refund %s — UNAVAILABLE (the reservation stays open, never rejected): %s',
                $refundRef,
                $unavailable->getMessage(),
            ), 'yellow');

            return 1;
        } catch (\Modules\Payment\Domain\Exceptions\RecoveryCasePersistenceFailed $notConfirmed) {
            // P1-FIN-RR-02 §D: a database failure during the manual-case
            // persistence is a FAILURE — never a reported manual-review
            // success. The output says exactly what is NOT confirmed and
            // where the operator must look.
            CLI::write(sprintf(
                'payment:retry-refund %s — RECOVERY CASE NOT CONFIRMED (no manual-review success is reported): %s',
                $refundRef,
                $notConfirmed->getMessage(),
            ), 'red');
            CLI::write('  The manual-review case could not be verifiably persisted. Nothing claimed success; inspect the payment.refund_recovery_persist_failed audit trail before disposition.', 'dark_gray');

            return 1;
        }

        $view = $outcome->view;

        $line = sprintf(
            'payment:retry-refund %s — %s%s%s',
            $refundRef,
            $outcome->outcome,
            $outcome->reason !== null ? sprintf(' (%s)', $outcome->reason) : '',
            $view !== null ? sprintf(': status=%s amount=%d %s', $view->status, $view->amountMinor, $view->currency) : '',
        );

        CLI::write($line, $this->colorFor($outcome->outcome));

        if ($outcome->outcome === RetryRefundOutcome::MANUAL_REVIEW) {
            CLI::write('  A durable manual-reconciliation case is open (spark payment:reconcile-refunds lists them); no automatic POST is possible for this posture.', 'dark_gray');
        }

        return $outcome->outcome === RetryRefundOutcome::REFUSED || $outcome->outcome === RetryRefundOutcome::UNAVAILABLE ? 1 : 0;
    }

    /** @return string the CI4 CLI color for one outcome */
    private function colorFor(string $outcome): string
    {
        return match ($outcome) {
            RetryRefundOutcome::RETRIED, RetryRefundOutcome::RECOVERED => 'green',
            RetryRefundOutcome::ALREADY_CLOSED => 'dark_gray',
            RetryRefundOutcome::ALREADY_IN_PROGRESS => 'yellow',
            RetryRefundOutcome::UNRESOLVED => 'yellow',
            RetryRefundOutcome::MANUAL_REVIEW => 'red',
            default => 'yellow',
        };
    }
}
