<?php

declare(strict_types=1);

namespace Modules\Creator\Domain\Entities;

/**
 * Creator payout profile entity (CRT-005).
 *
 * Holds PLAINTEXT values in memory only. Persistence encrypts the sensitive
 * fields at rest (CI4 Encryption via service('encrypter')) inside the payout
 * repository — the ONLY layer allowed to touch ciphertext (CRT-005, PRD
 * §10.1: "minimalkan data sensitif; gunakan token/reference provider bila
 * tersedia"). Values must never reach logs, audit context, or ViewModels.
 *
 * Column/field names are generic because the PRD does not define payout
 * channels or provider field names (TBD DEC-011 / DEC-006).
 *
 * @covers CRT-005
 */
final class CreatorPayoutProfile
{
    /** Sensitive fields that must be encrypted at rest and redacted everywhere else. */
    public const SENSITIVE_FIELDS = ['account_holder', 'account_number', 'routing_code'];

    public function __construct(
        public readonly ?int $id,
        public readonly int $userId,
        public readonly string $payoutMethod,
        public readonly string $accountHolder,
        public readonly string $accountNumber,
        public readonly ?string $routingCode,
        public readonly ?string $createdAt,
        public readonly ?string $updatedAt,
    ) {
    }

    /**
     * Named constructor from a repository row (plaintext values — the row
     * comes from the repository AFTER decryption).
     *
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: isset($row['id']) ? (int) $row['id'] : null,
            userId: (int) $row['user_id'],
            payoutMethod: (string) $row['payout_method'],
            accountHolder: (string) $row['account_holder'],
            accountNumber: (string) $row['account_number'],
            routingCode: $row['routing_code'] ?? null,
            createdAt: $row['created_at'] ?? null,
            updatedAt: $row['updated_at'] ?? null,
        );
    }

    /**
     * Static hydration seam for CI4 DataConverter (model $returnType binding).
     *
     * @param array<string, mixed> $row
     */
    public static function reconstruct(array $row): self
    {
        return self::fromRow($row);
    }

    /**
     * ViewModel-safe projection for owner display: sensitive values are
     * NEVER included; the UI only shows a "saved/updated" state and field
     * labels with empty values (CRT-005 display rule).
     *
     * @return array<string, mixed>
     */
    public function toSafeArray(): array
    {
        return [
            'id'            => $this->id,
            'user_id'       => $this->userId,
            'payout_method' => $this->payoutMethod,
            'saved_at'      => $this->updatedAt ?? $this->createdAt,
            'sensitive_fields_set' => self::SENSITIVE_FIELDS,
        ];
    }
}
