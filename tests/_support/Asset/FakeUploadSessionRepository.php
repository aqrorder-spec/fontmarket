<?php

declare(strict_types=1);

namespace Tests\Support\Asset;

use Modules\Asset\Domain\Contracts\AssetUploadSessionRepositoryInterface;
use Modules\Asset\Domain\Entities\AssetUploadSession;
use Modules\Asset\Domain\Enums\UploadStatus;

/**
 * In-memory fake for the asset_upload_sessions repository (integration lane).
 *
 * @covers STR-002 STR-003 STR-005 STR-006
 */
final class FakeUploadSessionRepository implements AssetUploadSessionRepositoryInterface
{
    /** @var array<int, AssetUploadSession> */
    public array $rows = [];

    private int $nextId = 1;

    public function insert(AssetUploadSession $session): AssetUploadSession
    {
        $stored = new AssetUploadSession(
            $this->nextId,
            $session->userId,
            $session->assetId,
            $session->finalClass,
            $session->kind,
            $session->stagingKey,
            $session->declaredSizeBytes,
            $session->declaredChecksum,
            $session->originalFilename,
            $session->productId,
            $session->status,
            $session->outcomeReason,
            $session->versionId,
            $session->expiresAt,
            $session->createdAt,
            $session->updatedAt,
        );
        $this->rows[$this->nextId] = $stored;
        $this->nextId++;

        return $stored;
    }

    public function update(AssetUploadSession $session): void
    {
        $id = $session->id ?? throw new \InvalidArgumentException('Cannot update without an id.');
        $this->rows[$id] = $session;
    }

    public function updateWhenStatus(int $id, UploadStatus $expected, AssetUploadSession $next): bool
    {
        $current = $this->rows[$id] ?? null;

        if ($current === null || $current->status !== $expected) {
            return false; // CAS lost: row vanished or moved concurrently.
        }

        $this->rows[$id] = $next;

        return true;
    }

    public function findById(int $id): ?AssetUploadSession
    {
        return $this->rows[$id] ?? null;
    }

    public function findByIdForOwner(int $id, int $userId): ?AssetUploadSession
    {
        $session = $this->rows[$id] ?? null;

        return $session !== null && $session->userId === $userId ? $session : null;
    }

    public function findActiveByUser(int $userId): array
    {
        $active = array_values(array_filter(
            $this->rows,
            static fn (AssetUploadSession $session): bool => $session->userId === $userId && $session->isActive(),
        ));

        usort($active, static fn (AssetUploadSession $a, AssetUploadSession $b): int => ($b->id ?? 0) <=> ($a->id ?? 0));

        return $active;
    }

    /** Test-support hook: drop one row outright (purge simulation). */
    public function purgeOne(int $id): void
    {
        unset($this->rows[$id]);
    }

    public function findExpiredPreCompletion(string $cutoff): array
    {
        $expired = array_values(array_filter(
            $this->rows,
            static fn (AssetUploadSession $session): bool => in_array($session->status->value, ['initiated', 'uploading'], true)
                && $session->expiresAt < $cutoff,
        ));

        usort($expired, static fn (AssetUploadSession $a, AssetUploadSession $b): int => ($a->id ?? 0) <=> ($b->id ?? 0));

        return $expired;
    }

    public function deleteOneIfStillExpired(int $id, string $cutoff): bool
    {
        $session = $this->rows[$id] ?? null;

        if ($session === null
            || ! in_array($session->status->value, ['initiated', 'uploading'], true)
            || ! ($session->expiresAt < $cutoff)
        ) {
            return false; // The conditional delete matched nothing.
        }

        unset($this->rows[$id]);

        return true;
    }

    public function purgeExpired(string $olderThanDatetime): int
    {
        $preCompletion = ['initiated', 'uploading'];
        $purged = 0;

        foreach ($this->rows as $id => $session) {
            if (in_array($session->status->value, $preCompletion, true) && $session->expiresAt < $olderThanDatetime) {
                unset($this->rows[$id]);
                $purged++;
            }
        }

        return $purged;
    }
}
