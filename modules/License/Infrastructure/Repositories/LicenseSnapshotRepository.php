<?php

declare(strict_types=1);

namespace Modules\License\Infrastructure\Repositories;

use Common\Time\Clock;
use Modules\License\Domain\Contracts\LicenseSnapshotRepositoryInterface;
use Modules\License\Domain\Entities\LicenseSnapshot;
use Modules\License\Infrastructure\Models\LicenseSnapshotsModel;

/**
 * CI4 query-builder repository for license_snapshots (LIC-003).
 *
 * Explicit projections only (PRD §27.2 rule 3 — no SELECT *); writes go
 * through the model's allowed-field protection. Insertions run inside the
 * issuance transaction owned by IssueEntitlementsForOrder (callers scope
 * the transaction; this repository shares the same connection). created_at
 * is supplied explicitly from the Clock (write-once facts, no updated_at).
 *
 * @covers LIC-003
 */
final class LicenseSnapshotRepository implements LicenseSnapshotRepositoryInterface
{
    /** Explicit projection: never SELECT * (PRD §27.2). */
    private const PROJECTION = 'id, order_item_id, license_option_id, license_template_id, '
        . 'terms_snapshot, currency, price_minor, template_version, created_at';

    public function __construct(
        private readonly LicenseSnapshotsModel $model,
        private readonly Clock $clock,
    ) {
    }

    public function insert(LicenseSnapshot $snapshot): int
    {
        $row           = $snapshot->toRow();
        $row['created_at'] = $this->clock->nowString();

        $id = $this->model->insert($row, true);

        return (int) $id;
    }

    public function findById(int $id): ?LicenseSnapshot
    {
        $row = $this->model->builder()
            ->select(self::PROJECTION)
            ->where('id', $id)
            ->limit(1)
            ->get()
            ->getRowArray();

        return $row === null ? null : LicenseSnapshot::fromRow($row);
    }
}
