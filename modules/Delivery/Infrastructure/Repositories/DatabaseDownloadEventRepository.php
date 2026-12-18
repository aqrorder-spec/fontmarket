<?php

declare(strict_types=1);

namespace Modules\Delivery\Infrastructure\Repositories;

use Common\Time\Clock;
use Modules\Delivery\Domain\Contracts\DownloadEventRepositoryInterface;
use Modules\Delivery\Domain\Entities\DownloadEvent;
use Modules\Delivery\Infrastructure\Models\DownloadEventModel;

/**
 * CI4 query-builder repository for download_events (STR-009).
 *
 * Explicit projections only (PRD §27.2 rule 3 — no SELECT *); append is
 * a single insert (safe inside the caller's open transaction — the
 * RequestDownload command scopes the grant+event transaction);
 * created_at is stamped manually from the injected Clock (the table has
 * no updated_at, so the model's timestamps stay off).
 *
 * @covers STR-009
 */
final class DatabaseDownloadEventRepository implements DownloadEventRepositoryInterface
{
    /** Explicit projection: never SELECT * (PRD §27.2). */
    private const PROJECTION = 'id, grant_id, entitlement_id, buyer_id, asset_version_id, '
        . 'result, reason, correlation_id, created_at';

    public function __construct(
        private readonly DownloadEventModel $model,
        private readonly Clock $clock,
    ) {
    }

    public function append(DownloadEvent $event): void
    {
        $row = $event->toRow();

        $row['created_at'] = $event->createdAt ?? $this->clock->nowString();

        $this->model->insert($row, false);
    }

    public function listForEntitlement(int $entitlementId, int $limit = 50): array
    {
        $rows = $this->model->builder()
            ->select(self::PROJECTION)
            ->where('entitlement_id', $entitlementId)
            ->orderBy('id', 'DESC')
            ->limit(max(1, $limit))
            ->get()
            ->getResultArray();

        return array_map(static fn (array $row): DownloadEvent => DownloadEvent::fromRow($row), $rows);
    }

    public function recent(int $limit = 50): array
    {
        $rows = $this->model->builder()
            ->select(self::PROJECTION)
            ->orderBy('id', 'DESC')
            ->limit(max(1, $limit))
            ->get()
            ->getResultArray();

        return array_map(static fn (array $row): DownloadEvent => DownloadEvent::fromRow($row), $rows);
    }
}
