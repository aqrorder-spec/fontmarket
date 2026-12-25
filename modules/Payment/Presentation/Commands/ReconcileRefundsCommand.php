<?php

declare(strict_types=1);

namespace Modules\Payment\Presentation\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Modules\Payment\Application\Commands\ReconcileRefunds;
use Modules\Payment\Application\Commands\ReconcileRefundsExitCode;
use Modules\Payment\Config\Services as PaymentServices;

/**
 * Refund reconciliation scan command (P1-RF-02 follow-up — retry &
 * recovery; WP-8): `spark payment:reconcile-refunds [--limit N]
 * [--dry-run]`.
 *
 * Walks the OPEN refund reservations (requested|approved) through the
 * §3.2 state table: known movement -> GET-only recovery; unknown
 * movement inside the safely-open idempotency window -> the exact POST
 * replay; expired/undocumented window -> a durable manual case — NEVER
 * a POST after the window expires. `--dry-run` classifies only: no
 * provider call of any kind, no state change (the preview posture).
 *
 * Idempotent and safe to re-run; intended cadence is an owner decision
 * (this module never edits app/Config/Tasks.php — the exact opt-in
 * schedule is documented in ADR-0034).
 *
 * Exit-code contract (FIN-CP02/F10 — the ops decision resolved: a
 * manual-review backlog is operator attention, not success):
 *   0 — clean scan AND an EMPTY manual-reconciliation worklist (the
 *       only exit exit-code-based scheduling may treat as success);
 *   1 — scan transport/lookup failures (the pre-existing semantics;
 *       precedence over the backlog signal);
 *   2 — clean scan but OPEN manual-reconciliation cases exist — the
 *       durable operator worklist is non-empty and a scheduler must
 *       be able to see it (see ReconcileRefundsExitCode).
 *
 * @covers PAY-007 P1-RF-02
 */
final class ReconcileRefundsCommand extends BaseCommand
{
    /** @var string */
    protected $group = 'payment';

    /** @var string */
    protected $name = 'payment:reconcile-refunds';

    /** @var string */
    protected $description = 'Scan OPEN refund reservations through the retry/recovery state table (GET-recovery + safe in-window replay + manual cases; --dry-run classifies only).';

    /** @var list<string> */
    protected $usage = [
        'spark payment:reconcile-refunds',
        'spark payment:reconcile-refunds --limit 50',
        'spark payment:reconcile-refunds --dry-run',
    ];

    /**
     * @param array<string, mixed>|list<string> $params
     */
    public function run(array $params)
    {
        $limit  = (int) (CLI::getOption('limit') ?? ReconcileRefunds::DEFAULT_LIMIT);
        $dryRun = CLI::getOption('dry-run') !== null;

        $result = PaymentServices::reconcileRefunds()->reconcile($limit, $dryRun);

        // The open manual cases are the operator worklist — fetched FIRST
        // so the summary color and the exit code key on the SAME clean-vs-
        // attention decision (the durable backlog across runs, not this
        // scan's manualReviewHeld count alone).
        $cases = PaymentServices::refundRecoveryCaseRepository()->listOpen(100);

        CLI::write(sprintf(
            'payment:reconcile-refunds%s — %d scanned, %d retryable, %d lookup-confirmed, %d resolved, %d pending-held, %d manually-held, %d already-closed, %d failed.',
            $dryRun ? ' (dry-run)' : '',
            $result->scanned,
            $result->retryable,
            $result->lookupConfirmed,
            $result->resolved,
            $result->pendingHeld,
            $result->manualReviewHeld,
            $result->alreadyClosed,
            $result->failed,
        ), $result->failed === 0 && $cases === [] ? 'green' : 'yellow');

        if ($cases !== []) {
            CLI::write(sprintf('payment:reconcile-refunds — %d open manual-reconciliation case(s):', count($cases)));

            foreach ($cases as $case) {
                CLI::write(sprintf(
                    '  #%d refund %s: %d %s (provider %s, capture "%s"), reason %s, opened %s',
                    (int) $case->id,
                    $case->refundRef,
                    $case->amountMinor,
                    $case->currency,
                    $case->provider,
                    $case->providerCaptureId ?? '(unknown)',
                    $case->reasonCode,
                    (string) $case->createdAt,
                ));
            }

            CLI::write('  Resolve with: spark payment:resolve-refund <refundRef> --decision=processed|rejected --evidence=<reference> --by <operatorUserId>', 'dark_gray');
        }

        // FIN-CP02/F10: the exit-code contract lives in the Application
        // mapper — 0 clean, 1 scan failures (unchanged), 2 manual-review
        // backlog (the operator attention a scheduler must see).
        return ReconcileRefundsExitCode::resolve($result->failed, count($cases));
    }
}
