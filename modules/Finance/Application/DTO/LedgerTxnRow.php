<?php

declare(strict_types=1);

namespace Modules\Finance\Application\DTO;

use Modules\Finance\Domain\Entities\LedgerTransaction;

/**
 * Ledger transaction row for the admin finance overview (FIN-003): who/what
 * moved money, with refs and the commission snapshot breadcrumb.
 *
 * @covers FIN-003
 */
final class LedgerTxnRow
{
    public function __construct(
        public readonly int $id,
        public readonly string $txnRef,
        public readonly string $kind,
        public readonly ?int $orderId,
        public readonly ?string $refundRef,
        public readonly ?string $payoutRef,
        public readonly string $currency,
        public readonly ?array $commissionConfigSnapshot,
        public readonly ?string $createdAt,
    ) {
    }

    public static function fromEntity(LedgerTransaction $transaction): self
    {
        return new self(
            $transaction->id,
            $transaction->txnRef,
            $transaction->kind,
            $transaction->orderId,
            $transaction->refundRef,
            $transaction->payoutRef,
            $transaction->currency,
            $transaction->commissionConfigSnapshot,
            $transaction->createdAt?->format('Y-m-d H:i:s'),
        );
    }

    /** @return array<string, mixed> ViewModel-safe payload */
    public function toArray(): array
    {
        return [
            'id'                => $this->id,
            'txn_ref'           => $this->txnRef,
            'kind'              => $this->kind,
            'order_id'          => $this->orderId,
            'refund_ref'        => $this->refundRef,
            'payout_ref'        => $this->payoutRef,
            'currency'          => $this->currency,
            'commission_config' => $this->commissionConfigSnapshot,
            'created_at'        => $this->createdAt,
        ];
    }
}
