<?php

declare(strict_types=1);

namespace Modules\Asset\Domain\Contracts;

use Modules\Asset\Domain\Entities\AssetUploadSession;
use Modules\Asset\Domain\Enums\UploadStatus;

/**
 * Repository contract for the `asset_upload_sessions` table (PRD §10.2).
 *
 * @covers STR-002 STR-003 STR-005 STR-006
 */
interface AssetUploadSessionRepositoryInterface
{
    /** Insert a new session row; returns the stored entity (id assigned). */
    public function insert(AssetUploadSession $session): AssetUploadSession;

    /** Update status/outcome/pointer columns (every machine transition). */
    public function update(AssetUploadSession $session): void;

    public function findById(int $id): ?AssetUploadSession;

    /**
     * Ownership-scoped read (IDOR guard anchor for the complete endpoint).
     */
    public function findByIdForOwner(int $id, int $userId): ?AssetUploadSession;

    /**
     * Active (non-terminal) sessions for a user — the "session progress"
     * surface of the creator upload area.
     *
     * @return list<AssetUploadSession>
     */
    public function findActiveByUser(int $userId): array;

    /**
     * STR-005 groundwork: purge sessions whose TTL expired while still in a
     * pre-completion state (incomplete uploads). Returns the number of
     * purged rows. The lifecycle/cleanup job owner is a NEEDS_REVIEW item
     * (real direct-to-storage multipart cleanup lands with the S3 adapter).
     */
    public function purgeExpired(string $olderThanDatetime): int;

    /**
     * AST-DC-02/08: compare-and-set update — the full row is written ONLY
     * while the row still carries the expected status (affected-rows === 1).
     * False = the row moved concurrently (another worker advanced it, or it
     * was purged) — the caller must re-read and must NOT retry blindly.
     */
    public function updateWhenStatus(int $id, UploadStatus $expected, AssetUploadSession $next): bool;

    /**
     * AST-DC-01: expired pre-completion sessions (initiated/uploading past
     * their TTL) with their staging keys — the purge use case's candidate
     * list. Post-completion and terminal rows NEVER appear here.
     *
     * @return list<AssetUploadSession>
     */
    public function findExpiredPreCompletion(string $cutoff): array;

    /**
     * AST-DC-01: conditional single-row purge — deletes the row ONLY while
     * it is still a pre-completion session past the cutoff (the
     * complete-vs-purge race resolves here: a row that completed between
     * the select and the delete is NOT deleted). Affected-rows === 1 → true.
     */
    public function deleteOneIfStillExpired(int $id, string $cutoff): bool;
}
