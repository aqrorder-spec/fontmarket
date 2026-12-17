<?php

declare(strict_types=1);

namespace Modules\Asset\Application\Commands;

use Common\Authorization\ActorContext;
use Common\Authorization\Authorizer;
use Common\Authorization\AuthorizationDeniedException;
use Common\Authorization\Permissions;
use Common\Identity\OpaqueId;
use Common\Time\Clock;
use Modules\Asset\Domain\Contracts\AssetUploadSessionRepositoryInterface;
use Modules\Asset\Domain\Entities\AssetUploadSession;
use Modules\Asset\Domain\Enums\AssetVisibility;
use Modules\Asset\Domain\ValueObjects\ObjectKey;

/**
 * Initiate an upload session (STR-002/STR-003; PRD §11.2 route
 * POST /creator/assets/upload-intents).
 *
 * Flow: authorize ASSETS_UPLOAD (creator upload area) -> create a session
 * row in `initiated` with a SERVER-GENERATED quarantine staging key. The
 * client's declared size/checksum are stored for the transport gate; the
 * client's filename is kept as display metadata ONLY and never becomes
 * part of any object key (STR-002 acceptance).
 *
 * The returned session exposes the staging coordinates through which the
 * COMPLETE step (or, later, a presigned PUT — STR-003 seam) writes bytes.
 *
 * @covers STR-002 STR-003
 */
final class InitiateUploadSession
{
    public function __construct(
        private readonly AssetUploadSessionRepositoryInterface $sessions,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @throws AuthorizationDeniedException actor lacks assets.upload
     * @throws \InvalidArgumentException    invalid class/kind/extension
     */
    public function handle(
        ActorContext $actor,
        string $finalClass,
        string $kind,
        string $extension,
        ?int $declaredSizeBytes = null,
        ?string $declaredChecksum = null,
        ?string $originalFilename = null,
        ?int $productId = null,
        int $sessionTtlSeconds = 86400,
    ): AssetUploadSession {
        Authorizer::forActor($actor)->requirePermission(Permissions::ASSETS_UPLOAD);

        $class = AssetVisibility::from($finalClass);

        if (! $class->isFinalClass()) {
            throw new \InvalidArgumentException('quarantine-staging is a system-internal class.');
        }

        // STR-002: staging key minted server-side from a fresh OpaqueId; the
        // extension is normalized (client input reduced to a safe token).
        $stagingKey = ObjectKey::forStaging(
            OpaqueId::generate(),
            self::normalizeExtension($extension),
        );

        $session = AssetUploadSession::initiate(
            userId: (int) $actor->userId,
            finalClass: $class,
            kind: $kind,
            stagingKey: $stagingKey,
            declaredSizeBytes: $declaredSizeBytes,
            declaredChecksum: $declaredChecksum,
            originalFilename: self::sanitizeFilename($originalFilename),
            productId: $productId,
            expiresAt: $this->clock->now()
                ->modify(sprintf('+%d seconds', max(60, $sessionTtlSeconds)))
                ->format('Y-m-d H:i:s'),
        );

        return $this->sessions->insert($session);
    }

    /** Lowercase alphanumeric extension token, max 8 chars. */
    private static function normalizeExtension(string $extension): string
    {
        $token = strtolower(preg_replace('/[^a-z0-9]/i', '', $extension) ?? '');

        if ($token === '') {
            throw new \InvalidArgumentException('An extension is required to mint a staging key.');
        }

        return substr($token, 0, 8);
    }

    /** Display-only filename (never used in any key — STR-002). */
    private static function sanitizeFilename(?string $filename): ?string
    {
        if ($filename === null || $filename === '') {
            return null;
        }

        return mb_substr($filename, 0, 255);
    }
}
