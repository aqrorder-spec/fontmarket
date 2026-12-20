<?php

declare(strict_types=1);

namespace Modules\Identity\Domain;

use RuntimeException;

/**
 * AUTH-002 token policy: purpose registry, time-to-live per purpose, and
 * the raw-token format/hash derivation.
 *
 * PRD-silent values (documented for the owner install gate — same style as
 * NotificationRules): the TTLs below are the shipped defaults;
 *   - email verification: 24 hours;
 *   - password reset: 1 hour.
 * Single-use semantics are enforced by the repository's consumed_at
 * transitions; one ACTIVE token per (user, purpose) is enforced by
 * deletePending() before every issue.
 */
final class IdentityTokenPolicy
{
    public const PURPOSE_EMAIL_VERIFY   = 'email_verify';
    public const PURPOSE_PASSWORD_RESET = 'password_reset';

    /** TBD (PRD silent): validity window for an email-verification link. */
    public const TTL_EMAIL_VERIFY_SECONDS = 86400;

    /** TBD (PRD silent): validity window for a password-reset link. */
    public const TTL_PASSWORD_RESET_SECONDS = 3600;

    /**
     * Hashed storage derivation (AUTH-002: never plaintext at rest).
     */
    public const HASH_ALGORITHM = 'sha256';

    private function __construct()
    {
    }

    /**
     * TTL for a purpose.
     */
    public static function ttlFor(string $purpose): int
    {
        return match ($purpose) {
            self::PURPOSE_EMAIL_VERIFY   => self::TTL_EMAIL_VERIFY_SECONDS,
            self::PURPOSE_PASSWORD_RESET => self::TTL_PASSWORD_RESET_SECONDS,
            default => throw new RuntimeException(sprintf('Unknown token purpose "%s".', $purpose)),
        };
    }

    /**
     * Human-readable validity window for email copy (e.g. "24 hour(s)").
     */
    public static function ttlLabel(string $purpose): string
    {
        return sprintf('%d hour(s)', (int) (self::ttlFor($purpose) / 3600));
    }

    /**
     * Generates a fresh raw token: 64 lowercase hex chars from 32 random
     * bytes (256 bits of entropy — the whole hex alphabet keeps the
     * email-link payload URL-safe with no escaping concerns).
     */
    public static function generateRawToken(): string
    {
        return bin2hex(random_bytes(32));
    }

    /**
     * At-rest form of a raw token: SHA-256 hex (64 chars) — AUTH-002
     * acceptance criterion "tidak disimpan dalam bentuk plaintext".
     */
    public static function hashOf(string $rawToken): string
    {
        return hash(self::HASH_ALGORITHM, $rawToken);
    }
}
