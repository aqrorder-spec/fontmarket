<?php

declare(strict_types=1);

namespace Modules\License\Domain\Contracts;

use Modules\License\Domain\Entities\LicenseSnapshot;

/**
 * Repository contract for license_snapshots (LIC-003; CONVENTIONS.md:
 * interfaces in Domain/Contracts, CI4 implementations in Infrastructure).
 *
 * Snapshots are write-once purchase facts: insert happens exactly once per
 * order item (UNIQUE order_item_id) and every later access is a read.
 *
 * @covers LIC-003
 */
interface LicenseSnapshotRepositoryInterface
{
    /**
     * Insert a purchase-time snapshot; returns the new id. Called inside the
     * issuance transaction owned by IssueEntitlementsForOrder — callers
     * scope the transaction, this insert shares it.
     */
    public function insert(LicenseSnapshot $snapshot): int;

    /** Read by id; null when absent (read path never throws). */
    public function findById(int $id): ?LicenseSnapshot;
}
