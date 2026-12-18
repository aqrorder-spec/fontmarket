<?php

declare(strict_types=1);

namespace Modules\Payment\Application\DTO;

/**
 * Any-scope payment attempt summary row (the future Admin monitor's
 * listing element — PAY-006 operational visibility; the Admin surface
 * gates ORDERS_ANY_READ / its own permission at ITS boundary, this DTO
 * carries no permission logic).
 *
 * @covers PAY-006
 */
final class PaymentAttemptSummary
{
    public function __construct(
        public readonly int $id,
        public readonly string $attemptRef,
        public readonly int $orderId,
        public readonly string $provider,
        public readonly string $status,
        public readonly int $amountMinor,
        public readonly string $currency,
        public readonly ?string $createdAt,
        public readonly ?string $expiresAt,
    ) {
    }

    /**
     * @param array<string, mixed> $row repository row projection
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: (int) ($row['id'] ?? 0),
            attemptRef: (string) ($row['attempt_ref'] ?? ''),
            orderId: (int) ($row['order_id'] ?? 0),
            provider: (string) ($row['provider'] ?? ''),
            status: (string) ($row['status'] ?? ''),
            amountMinor: (int) ($row['amount_minor'] ?? 0),
            currency: (string) ($row['currency'] ?? ''),
            createdAt: isset($row['created_at']) && $row['created_at'] !== null ? (string) $row['created_at'] : null,
            expiresAt: isset($row['expires_at']) && $row['expires_at'] !== null ? (string) $row['expires_at'] : null,
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id'          => $this->id,
            'attempt_ref' => $this->attemptRef,
            'order_id'    => $this->orderId,
            'provider'    => $this->provider,
            'status'      => $this->status,
            'amount_minor' => $this->amountMinor,
            'currency'    => $this->currency,
            'created_at'  => $this->createdAt,
            'expires_at'  => $this->expiresAt,
        ];
    }
}
