<?php

declare(strict_types=1);

namespace Modules\Payment\Presentation\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Modules\Payment\Domain\Entities\RefundRecoveryCase;
use Modules\Payment\Config\Services as PaymentServices;

/**
 * Manual refund recovery-case resolution command (P1-RF-02 follow-up —
 * retry & recovery; WP-8): `spark payment:resolve-refund <refundRef>
 * --decision=processed|rejected --evidence=<reference>
 * --by=<operatorUserId>`.
 *
 * The SEPARATELY AUTHORIZED disposition: the operator's decision, actor
 * identity, and evidence reference are captured on the case; the SAME
 * reservation converges through the canonical finalizer; no provider
 * call is ever issued and no second refund row is ever created. A
 * genuinely new refund for the buyer is ProcessRefund's separately
 * authorized surface with a fresh cap check — never this command.
 *
 * @covers PAY-007 P1-RF-02
 */
final class ResolveRefundCommand extends BaseCommand
{
    /** @var string */
    protected $group = 'payment';

    /** @var string */
    protected $name = 'payment:resolve-refund';

    /** @var string */
    protected $description = 'Manually resolve a refund recovery case (operator disposition + evidence; the SAME reservation converges — never another provider refund).';

    /** @var list<string> */
    protected $usage = [
        'spark payment:resolve-refund <refundRef> --decision=processed --evidence="<reference>" --by=<operatorUserId>',
        'spark payment:resolve-refund <refundRef> --decision=rejected --evidence="<reference>" --by=<operatorUserId>',
    ];

    /**
     * @param array<string, mixed>|list<string> $params
     */
    public function run(array $params)
    {
        $refundRef = isset($params[0]) ? trim((string) $params[0]) : '';

        if ($refundRef === '') {
            CLI::error('A refundRef positional argument is required.');
            CLI::write('usage: spark payment:resolve-refund <refundRef> --decision=processed|rejected --evidence=<reference> --by=<operatorUserId>', 'dark_gray');

            return 1;
        }

        $decision   = trim((string) (CLI::getOption('decision') ?? ''));
        $evidence   = trim((string) (CLI::getOption('evidence') ?? ''));
        $operatorId = (int) (CLI::getOption('by') ?? 0);

        if ($decision === '' || $evidence === '' || $operatorId <= 0) {
            CLI::error('The manual resolution requires --decision=processed|rejected, --evidence=<reference>, and --by=<operatorUserId> (the operator identity and evidence are the audit record).');

            return 1;
        }

        try {
            $view = PaymentServices::resolveRefundManually()->handle($refundRef, $operatorId, $decision, $evidence);
        } catch (\RuntimeException $refused) {
            CLI::write(sprintf('payment:resolve-refund %s — REFUSED: %s', $refundRef, $refused->getMessage()), 'red');

            return 1;
        }

        CLI::write(sprintf(
            'payment:resolve-refund %s — case resolved (%s, evidence "%s", operator %d); refund status=%s.',
            $refundRef,
            $decision,
            $evidence,
            $operatorId,
            $view->status,
        ), 'green');

        if (! in_array($decision, [RefundRecoveryCase::RESOLUTION_PROCESSED, RefundRecoveryCase::RESOLUTION_REJECTED], true)) {
            // unreachable — the use case validated first; kept for safety
            return 1;
        }

        return 0;
    }
}
