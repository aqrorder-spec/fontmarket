<?php

declare(strict_types=1);

namespace Tests\Support\Delivery;

use Modules\Delivery\Domain\Contracts\DownloadGrantRepositoryInterface;
use Modules\Delivery\Domain\Entities\DownloadGrant;
use Modules\Delivery\Domain\Enums\GrantStatus;

/**
 * In-memory download-grant repository (STR-008 unit lane).
 *
 * Row-shaped (array) storage so the window/count/list semantics match the
 * SQL repository string comparisons exactly; entities hydrate on read.
 */
final class InMemoryDownloadGrantRepository implements DownloadGrantRepositoryInterface
{
    /** @var array<int, array<string, mixed>> */
    private array $rows = [];

    private int $nextId = 1;

    /**
     * Insert-only construction helper for tests seeding state directly.
     */
    public function __construct(array $grants = [])
    {
        foreach ($grants as $grant) {
            $this->insert($grant);
        }
    }

    public function find(int $id): ?DownloadGrant
    {
        return isset($this->rows[$id]) ? DownloadGrant::fromRow($this->rows[$id]) : null;
    }

    public function findByRef(string $grantRef): ?DownloadGrant
    {
        foreach ($this->rows as $row) {
            if ($row['grant_ref'] === $grantRef) {
                return DownloadGrant::fromRow($row);
            }
        }

        return null;
    }

    public function insert(DownloadGrant $grant): DownloadGrant
    {
        $row = $grant->toRow();
        $row['created_at'] = $grant->createdAt ?? '2026-12-18 10:00:00';
        $row['updated_at'] = $grant->updatedAt ?? '2026-12-18 10:00:00';

        $id = $this->nextId++;
        $row['id'] = $id;

        $this->rows[$id] = $row;

        return $grant->withIdentity($id, (string) $row['created_at'], (string) $row['updated_at']);
    }

    public function markRedeemed(int $id, \DateTimeImmutable $at): bool
    {
        // DEL-001 (wave 3): atomic redemption — only an ISSUED grant moves.
        if (! isset($this->rows[$id]) || $this->rows[$id]['status'] !== GrantStatus::ISSUED->value) {
            return false;
        }

        $this->rows[$id]['status']     = GrantStatus::REDEEMED->value;
        $this->rows[$id]['updated_at'] = $at->format('Y-m-d H:i:s');

        return true;
    }

    public function markExpired(int $id, \DateTimeImmutable $at): bool
    {
        // DEL-001 (wave 3): the lazy expiry never overwrites a redemption.
        if (! isset($this->rows[$id]) || $this->rows[$id]['status'] !== GrantStatus::ISSUED->value) {
            return false;
        }

        $this->rows[$id]['status']     = GrantStatus::EXPIRED->value;
        $this->rows[$id]['updated_at'] = $at->format('Y-m-d H:i:s');

        return true;
    }

    public function countIssuedSince(int $entitlementId, \DateTimeImmutable $since): int
    {
        $cutoff = $since->format('Y-m-d H:i:s');

        $count = 0;

        foreach ($this->rows as $row) {
            if ((int) $row['entitlement_id'] !== $entitlementId) {
                continue;
            }

            if ($row['status'] === GrantStatus::REVOKED->value) {
                continue;
            }

            if ((string) $row['created_at'] >= $cutoff) {
                $count++;
            }
        }

        return $count;
    }

    public function listExpired(\DateTimeImmutable $at, int $limit): array
    {
        $cutoff = $at->format('Y-m-d H:i:s');

        $selected = [];

        foreach ($this->rows as $row) {
            if ($row['status'] === GrantStatus::ISSUED->value && (string) $row['expires_at'] < $cutoff) {
                $selected[] = DownloadGrant::fromRow($row);
            }
        }

        return array_slice($selected, 0, max(1, $limit));
    }

    public function latestActiveForBuyer(int $entitlementId, int $buyerId): ?DownloadGrant
    {
        $latest = null;

        foreach ($this->rows as $row) {
            if ((int) $row['entitlement_id'] !== $entitlementId || (int) $row['buyer_id'] !== $buyerId) {
                continue;
            }

            if ($row['status'] !== GrantStatus::ISSUED->value) {
                continue;
            }

            if ($latest === null || (int) $row['id'] > (int) $latest['id']) {
                $latest = $row;
            }
        }

        return $latest === null ? null : DownloadGrant::fromRow($latest);
    }

    public function listForBuyerEntitlement(int $buyerId, int $entitlementId, int $limit = 50): array
    {
        $selected = [];

        foreach ($this->rows as $row) {
            if ((int) $row['buyer_id'] === $buyerId && (int) $row['entitlement_id'] === $entitlementId) {
                $selected[] = $row;
            }
        }

        usort($selected, static fn (array $a, array $b): int => (int) $b['id'] <=> (int) $a['id']);

        return array_map(
            static fn (array $row): DownloadGrant => DownloadGrant::fromRow($row),
            array_slice($selected, 0, max(1, $limit)),
        );
    }

    /**
     * Raw row exposure for test assertions.
     *
     * @return array<int, array<string, mixed>>
     */
    public function rows(): array
    {
        return $this->rows;
    }
}
