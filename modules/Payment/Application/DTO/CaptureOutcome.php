<?php

declare(strict_types=1);

namespace Modules\Payment\Application\DTO;

/**
 * Capture-on-return outcome (PAY-005 wave 4).
 *
 * status vocabulary:
 *   - 'captured'        — the provider capture succeeded and the shared
 *                        settlement protocol COMMITTED it;
 *   - 'already_settled' — the attempt is already verified (webhook or an
 *                        earlier landing raced us) — nothing re-runs;
 *   - 'no_effect'      — the capture closed without a business effect
 *                        (no attempt, terminal attempt status, declined
 *                        capture — the webhook lanes own failure state
 *                        transitions — or an amount mismatch);
 *   - 'unresolved'     — the attempt carries no provider reference.
 */
final class CaptureOutcome
{
    public const CAPTURED = 'captured';

    public const ALREADY_SETTLED = 'already_settled';

    public const NO_EFFECT = 'no_effect';

    public const UNRESOLVED = 'unresolved';

    public function __construct(
        public readonly string $status,
        public readonly string $reason,
        public readonly ?string $providerTxnId = null,
    ) {
    }

    public static function captured(string $providerTxnId): self
    {
        return new self(self::CAPTURED, 'provider capture committed', $providerTxnId);
    }

    public static function alreadySettled(): self
    {
        return new self(self::ALREADY_SETTLED, 'transaction already verified');
    }

    public static function noEffect(string $reason): self
    {
        return new self(self::NO_EFFECT, $reason);
    }

    public static function unresolved(string $reason): self
    {
        return new self(self::UNRESOLVED, $reason);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'status'          => $this->status,
            'reason'          => $this->reason,
            'provider_txn_id' => $this->providerTxnId,
        ];
    }
}
