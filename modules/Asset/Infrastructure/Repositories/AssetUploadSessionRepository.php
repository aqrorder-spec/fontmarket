<?php

declare(strict_types=1);

namespace Modules\Asset\Infrastructure\Repositories;

use Modules\Asset\Domain\Contracts\AssetUploadSessionRepositoryInterface;
use Modules\Asset\Domain\Entities\AssetUploadSession;
use Modules\Asset\Domain\Enums\UploadStatus;
use Modules\Asset\Infrastructure\Models\AssetUploadSessionsModel;

/**
 * CI4 query-builder repository for asset_upload_sessions (PRD §10.2).
 *
 * @covers STR-002 STR-003 STR-005 STR-006
 */
final class AssetUploadSessionRepository implements AssetUploadSessionRepositoryInterface
{
    private const PROJECTION = 'id, user_id, asset_id, asset_class, kind, staging_key, declared_size_bytes, '
        . 'declared_checksum, original_filename, product_id, status, outcome_reason, asset_version_id, '
        . 'expires_at, created_at, updated_at';

    public function __construct(private readonly AssetUploadSessionsModel $model)
    {
    }

    public function insert(AssetUploadSession $session): AssetUploadSession
    {
        $this->model->insert($session->toRow(), true);

        return $this->findById((int) $this->model->getInsertID())
            ?? throw new \RuntimeException('Inserted session could not be re-read.');
    }

    public function update(AssetUploadSession $session): void
    {
        $id = $session->id ?? throw new \InvalidArgumentException('Cannot update a session without an id.');

        $this->model->update($id, $session->toRow());
    }

    public function updateWhenStatus(int $id, UploadStatus $expected, AssetUploadSession $next): bool
    {
        // AST-DC-02/08 CAS: the full-row UPDATE carries the expected status
        // in the WHERE — a row raced past the expected state by a
        // concurrent writer (or purged) moves NOTHING and returns false.
        $this->model->builder()
            ->where('id', $id)
            ->where('status', $expected->value)
            ->update($next->toRow());

        return $this->model->db()->affectedRows() === 1;
    }

    public function findById(int $id): ?AssetUploadSession
    {
        $row = $this->model->builder()
            ->select(self::PROJECTION)
            ->where('id', $id)
            ->limit(1)
            ->get()
            ->getRowArray();

        return $row === null ? null : AssetUploadSession::fromRow($row);
    }

    public function findByIdForOwner(int $id, int $userId): ?AssetUploadSession
    {
        $row = $this->model->builder()
            ->select(self::PROJECTION)
            ->where('id', $id)
            ->where('user_id', $userId)
            ->limit(1)
            ->get()
            ->getRowArray();

        return $row === null ? null : AssetUploadSession::fromRow($row);
    }

    public function findActiveByUser(int $userId): array
    {
        $active = array_map(
            static fn (UploadStatus $status): string => $status->value,
            array_filter(UploadStatus::cases(), static fn (UploadStatus $status): bool => ! $status->isTerminal()),
        );

        $rows = $this->model->builder()
            ->select(self::PROJECTION)
            ->where('user_id', $userId)
            ->whereIn('status', $active)
            ->orderBy('id', 'DESC')
            ->get()
            ->getResultArray();

        return array_map(
            static fn (array $row): AssetUploadSession => AssetUploadSession::fromRow($row),
            $rows,
        );
    }

    public function purgeExpired(string $olderThanDatetime): int
    {
        // STR-005 groundwork: pre-completion sessions past their TTL are
        // removable; completed/terminal sessions are history and stay.
        $preCompletion = [
            UploadStatus::INITIATED->value,
            UploadStatus::UPLOADING->value,
        ];

        $builder = $this->model->builder();

        $builder->where('expires_at <', $olderThanDatetime)
            ->whereIn('status', $preCompletion);

        try {
            return $builder->delete();
        } catch (\Throwable) {
            // Purge is best-effort (cleanup job retries); never bubble into
            // request paths.
            return 0;
        }
    }

    public function findExpiredPreCompletion(string $cutoff): array
    {
        $rows = $this->model->builder()
            ->select(self::PROJECTION)
            ->where('expires_at <', $cutoff)
            ->whereIn('status', [UploadStatus::INITIATED->value, UploadStatus::UPLOADING->value])
            ->orderBy('id', 'ASC')
            ->get()
            ->getResultArray();

        return array_map(
            static fn (array $row): AssetUploadSession => AssetUploadSession::fromRow($row),
            $rows,
        );
    }

    public function deleteOneIfStillExpired(int $id, string $cutoff): bool
    {
        // AST-DC-01: the conditional delete carries the pre-completion +
        // expiry guards in the WHERE — a session that completed between the
        // candidate select and this delete is NOT deleted (affected 0).
        $this->model->builder()
            ->where('id', $id)
            ->where('expires_at <', $cutoff)
            ->whereIn('status', [UploadStatus::INITIATED->value, UploadStatus::UPLOADING->value])
            ->delete();

        return $this->model->db()->affectedRows() === 1;
    }
}
