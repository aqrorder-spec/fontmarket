<?php

declare(strict_types=1);

namespace Tests\Support\Delivery;

use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use Modules\License\Application\Contracts\EntitlementQueryInterface;
use Modules\License\Application\DTO\EntitlementDetail;

/**
 * Canned License entitlement reads for the Delivery unit lane (STR-008).
 *
 * Rows are joined-shaped arrays keyed like EntitlementDetail::fromRow
 * inputs, plus a `buyer_id` column the real query filters on (the DTO
 * itself does not carry the buyer — the query scopes it). Status must be
 * 'active' for findActiveForAssetVersion to resolve (the real seam's
 * ACTIVE-only semantics).
 */
final class FakeLicenseEntitlementQuery implements EntitlementQueryInterface
{
    /** @var array<int, array<string, mixed>> */
    private array $rows = [];

    /**
     * @param array<int, array<string, mixed>> $rows raw rows keyed by entitlement id
     */
    public function __construct(array $rows = [])
    {
        foreach ($rows as $row) {
            $this->rows[(int) $row['id']] = $row;
        }
    }

    /**
     * @param array<string, mixed> $row
     */
    public function addRow(array $row): void
    {
        $this->rows[(int) $row['id']] = $row;
    }

    public function findForBuyer(int $buyerId, int $entitlementId): ?EntitlementDetail
    {
        $row = $this->rows[$entitlementId] ?? null;

        if ($row === null || (int) $row['buyer_id'] !== $buyerId) {
            return null;
        }

        return EntitlementDetail::fromRow($row);
    }

    public function findActiveForAssetVersion(int $userId, int $assetVersionId): ?EntitlementDetail
    {
        foreach ($this->rows as $row) {
            if (
                (int) $row['buyer_id'] === $userId
                && (int) ($row['asset_version_id'] ?? 0) === $assetVersionId
                && ($row['status'] ?? '') === 'active'
            ) {
                return EntitlementDetail::fromRow($row);
            }
        }

        return null;
    }

    public function findActiveForProduct(int $userId, int $productId): ?EntitlementDetail
    {
        foreach ($this->rows as $row) {
            if (
                (int) $row['buyer_id'] === $userId
                && (int) ($row['product_id'] ?? 0) === $productId
                && ($row['status'] ?? '') === 'active'
            ) {
                return EntitlementDetail::fromRow($row);
            }
        }

        return null;
    }

    /**
     * The canned list is empty by design: no test in the Delivery lane
     * consumes the buyer library listing (License's own lane covers it).
     *
     * @return PageResult<EntitlementDetail>
     */
    public function listForBuyer(int $buyerId, PageRequest $page): PageResult
    {
        return new PageResult([], $page->page, $page->perPage, 0);
    }
}
