<?php

declare(strict_types=1);

namespace Modules\Asset\Application\DTO;

/**
 * Issued temporary access for an authorized download request (STR-008).
 *
 * `url` is null when the bound storage adapter cannot presign (e.g. the
 * LocalFilesystemAdapter dev default) — in that mode the Delivery module
 * streams the bytes through the server (download proxy posture), which is
 * also the posture required for strict one-time/revocable delivery
 * (PRD §6.8 presigned-URL cautions).
 *
 * The URL — when present — is a short-TTL bearer credential (see the
 * EntitlementQueryInterface docblock). Never persist it, never log it
 * (PRD §6.12 / CONVENTIONS.md log redaction).
 *
 * @covers STR-008
 */
final readonly class TemporaryAccess
{
    public function __construct(
        public readonly int $assetVersionId,
        public readonly ?string $url,
        /** Expiry moment (DB datetime string) of the temporary access. */
        public readonly string $expiresAt,
        public readonly int $entitlementId,
    ) {
    }

    public function isProxied(): bool
    {
        return $this->url === null;
    }
}
