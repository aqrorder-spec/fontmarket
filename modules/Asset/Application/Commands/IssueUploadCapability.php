<?php

declare(strict_types=1);

namespace Modules\Asset\Application\Commands;

use Common\Authorization\ActorContext;
use Common\Authorization\Authorizer;
use Common\Authorization\AuthorizationDeniedException;
use Common\Authorization\Permissions;
use Common\Time\Clock;
use Modules\Asset\Application\DTO\UploadCapability;
use Modules\Asset\Config\AssetRules;
use Modules\Asset\Domain\Contracts\AssetUploadSessionRepositoryInterface;
use Modules\Asset\Domain\Entities\AssetUploadSession;
use Modules\Asset\Domain\Exceptions\AssetNotFound;
use Modules\Asset\Domain\Exceptions\InvalidUploadState;
use Modules\Asset\Infrastructure\Adapters\Storage\S3PresignedAdapterInterface;
use Modules\Asset\Infrastructure\Adapters\Storage\StorageAdapterInterface;

/**
 * Issue the presigned direct-upload capability for a session (S3-M02;
 * AST-S3-01/AST-S3-04) — the ONE sanctioned presignUpload() wiring site
 * (the characterization freeze's GUARD-A allowlist names this file).
 *
 * The capability is a short-TTL bearer credential bound to EXACTLY the
 * session's SERVER-MINTED staging key + the PUT method + the octet-stream
 * contract + an expiry capped by the session's own TTL window. It is
 * issued ONLY to the owning creator, ONLY while the session is still
 * pre-completion — a foreign session resolves the same AssetNotFound as
 * an unknown one (no existence reveal, the CompleteUploadSession posture).
 *
 * The URL lives ONLY in the returned DTO (JSON response) — never a DB
 * column, never flashdata, never a log (AST-DC-07 redaction posture).
 *
 * Proxied posture: when the bound storage adapter cannot presign (the
 * LocalFilesystemAdapter dev default) the command answers NULL and the
 * client falls back to the multipart path — API compatibility retained.
 *
 * @covers S3-M02
 */
final class IssueUploadCapability
{
    /** Capability ceiling: never longer than 15 minutes, even for a young session. */
    public const CAPABILITY_TTL_SECONDS = 900;

    public function __construct(
        private readonly AssetUploadSessionRepositoryInterface $sessions,
        private readonly StorageAdapterInterface $storage,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @throws AuthorizationDeniedException actor lacks assets.upload
     * @throws AssetNotFound                unknown session OR another creator's session (same answer)
     * @throws InvalidUploadState           session expired, or no longer pre-completion
     *
     * @return UploadCapability|null the capability, or NULL when the adapter cannot presign (proxied fallback)
     */
    public function handle(ActorContext $actor, int $sessionId): ?UploadCapability
    {
        Authorizer::forActor($actor)->requirePermission(Permissions::ASSETS_UPLOAD);

        $session = $this->sessions->findByIdForOwner($sessionId, (int) $actor->userId)
            ?? throw AssetNotFound::forUploadSession($sessionId);

        // The session's own TTL window governs (AST-DC-08 posture: expired
        // pre-completion rows are purge material — a capability may never
        // outlive the window it grants access within).
        $now = $this->clock->now();
        $nowString = $now->format('Y-m-d H:i:s');

        if ($session->expiresAt !== '' && $session->expiresAt < $nowString) {
            throw InvalidUploadState::sessionExpired($session->expiresAt, $nowString);
        }

        if (! in_array($session->status->value, ['initiated', 'uploading'], true)) {
            throw InvalidUploadState::sessionNotActive($session->status->value);
        }

        // Proxied posture: no presigning adapter, no capability.
        if (! $this->storage instanceof S3PresignedAdapterInterface) {
            return null;
        }

        // The presigned TTL is capped by BOTH the capability ceiling and
        // the session's remaining window (AST-S3-04: the URL never outlives
        // the session that authorizes it).
        $ttl = self::CAPABILITY_TTL_SECONDS;

        if ($session->expiresAt !== '') {
            $remaining = (new \DateTimeImmutable($session->expiresAt))->getTimestamp() - $now->getTimestamp();

            if ($remaining > 0) {
                $ttl = min($ttl, $remaining);
            }
        }

        $presigned = $this->storage->presignUpload(
            $session->stagingKey->value,
            'application/octet-stream',
            $ttl,
        );

        return UploadCapability::forSession(
            (int) ($session->id ?? $sessionId),
            $presigned,
            AssetRules::MAX_UPLOAD_BYTES,
        );
    }
}
