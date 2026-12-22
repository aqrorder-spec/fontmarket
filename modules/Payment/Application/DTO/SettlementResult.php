<?php

declare(strict_types=1);

namespace Modules\Payment\Application\DTO;

/**
 * Settlement result envelope (session-19): the disposition plus the
 * canonical transaction row identity the settlement resolved to.
 */
final class SettlementResult
{
    public function __construct(
        public readonly SettlementStatus $status,
        public readonly int $transactionId,
    ) {
    }

    public static function committed(int $transactionId): self
    {
        return new self(SettlementStatus::COMMITTED, $transactionId);
    }

    public static function alreadySettled(int $transactionId): self
    {
        return new self(SettlementStatus::ALREADY_SETTLED, $transactionId);
    }
}
