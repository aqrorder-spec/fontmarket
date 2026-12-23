<?php

declare(strict_types=1);

namespace Modules\Payment\Application\DTO;

/**
 * Reconciliation result semantics (session-19, F-09): explicit, separate
 * counters — a settlement is counted as committed ONLY after a confirmed
 * database commit; rolled-back, commit-refused and ambiguous-commit
 * outcomes count as failed, never as synchronized.
 *
 *   scanned         — attempts examined this run;
 *   committed       — settlements THIS run confirmed committed (the
 *                     former 'synchronized', now commit-confirmed only);
 *   alreadySettled  — attempts found already verified (cheap pre-check or
 *                     the locked re-read after racing a webhook/worker);
 *   unresolved       — examined but not synchronizable (no reference,
 *                     inquiry failed, provider-unknown/pending, amount
 *                     mismatch);
 *   failed          — synchronization attempted and NOT confirmed
 *                     committed (rolled back, commit refused, ambiguous
 *                     commit, effect-write failure).
 */
final class ReconciliationResult
{
    public function __construct(
        public readonly int $scanned,
        public readonly int $committed,
        public readonly int $alreadySettled,
        public readonly int $unresolved,
        public readonly int $failed,
        public readonly int $recovered = 0,
    ) {
    }

    /**
     * Legacy key shape (the CLI line + older callers): 'synchronized'
     * equals the commit-confirmed counter only.
     *
     * @return array{scanned: int, synchronized: int, already_settled: int, unresolved: int, failed: int}
     */
    public function toArray(): array
    {
        return [
            'scanned'        => $this->scanned,
            'synchronized'   => $this->committed,
            'already_settled' => $this->alreadySettled,
            'unresolved'     => $this->unresolved,
            'failed'         => $this->failed,
        ];
    }
}
