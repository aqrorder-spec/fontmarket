<?php

declare(strict_types=1);

namespace Modules\Identity\Domain\Entities;

/**
 * One expiring, single-use, hashed security token (AUTH-002 acceptance
 * criteria: "Token memiliki masa berlaku, hanya dapat dipakai sesuai
 * policy, dan tidak disimpan dalam bentuk plaintext yang dapat dibaca").
 *
 * Backed by the `identity_tokens` table; two purposes (IdentityTokenPolicy):
 *   - email_verify       (email-address verification link)
 *   - password_reset     (password-reset link)
 *
 * Storage policy: `tokenHash` is the SHA-256 of the raw token — the raw
 * value exists only in the delivered email, never at rest.
 *
 * Hydration note: Infrastructure\Models\IdentityTokenModel declares this
 * class as $returnType, so it must stay constructor-less with public
 * properties (CI4 instantiates it with no arguments during find()/first()
 * hydration); typed coercion is centralized in fromRow() (PRD §27.2).
 */
final class IdentityToken
{
    public int $id = 0;

    /** Owning Shield user id (users.id). */
    public int $userId = 0;

    /** One of IdentityTokenPolicy::PURPOSE_*. */
    public string $purpose = '';

    /** SHA-256 hex of the raw token (64 chars) — never the raw value. */
    public string $tokenHash = '';

    /** 'Y-m-d H:i:s' expiry timestamp (inclusive bound: still valid AT it). */
    public string $expiresAt = '';

    /** 'Y-m-d H:i:s' consumption timestamp; null while unused. */
    public ?string $consumedAt = null;

    /** @var string|null 'Y-m-d H:i:s', set by the model timestamps. */
    public ?string $createdAt = null;

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        $token              = new self();
        $token->id          = (int) ($row['id'] ?? 0);
        $token->userId      = (int) ($row['user_id'] ?? 0);
        $token->purpose     = (string) ($row['purpose'] ?? '');
        $token->tokenHash   = (string) ($row['token_hash'] ?? '');
        $token->expiresAt   = (string) ($row['expires_at'] ?? '');
        $token->consumedAt  = isset($row['consumed_at']) && $row['consumed_at'] !== null
            ? (string) $row['consumed_at']
            : null;
        $token->createdAt   = isset($row['created_at']) && $row['created_at'] !== null
            ? (string) $row['created_at']
            : null;

        return $token;
    }

    /**
     * Persistence shape (subset the model may write — $allowedFields mirrors it).
     *
     * @return array<string, mixed>
     */
    public function toRow(): array
    {
        return [
            'user_id'     => $this->userId,
            'purpose'     => $this->purpose,
            'token_hash'  => $this->tokenHash,
            'expires_at'  => $this->expiresAt,
            'consumed_at' => $this->consumedAt,
        ];
    }
}
