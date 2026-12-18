<?php

declare(strict_types=1);

namespace Tests\Support\License;

use Modules\License\Domain\Contracts\LicenseSnapshotRepositoryInterface;
use Modules\License\Domain\Entities\LicenseSnapshot;

/**
 * In-memory license_snapshots repository (License module test lanes):
 * satisfies the snapshot repository contract with array storage; ids are
 * assigned on insert so paired entitlement fakes can reference them.
 */
final class InMemoryLicenseSnapshotRepository implements LicenseSnapshotRepositoryInterface
{
    /** @var array<int, LicenseSnapshot> */
    public array $rows = [];

    private int $nextId = 1;

    public function insert(LicenseSnapshot $snapshot): int
    {
        $id = $this->nextId++;

        $this->rows[$id] = LicenseSnapshot::fromRow(array_merge($snapshot->toRow(), ['id' => $id]));

        return $id;
    }

    public function findById(int $id): ?LicenseSnapshot
    {
        return $this->rows[$id] ?? null;
    }
}
