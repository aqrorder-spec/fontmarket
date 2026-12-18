<?php

declare(strict_types=1);

namespace Modules\Delivery\Application\Queries;

use Modules\Delivery\Application\Contracts\DownloadGrantQueryInterface;
use Modules\Delivery\Domain\Contracts\DownloadGrantRepositoryInterface;
use Modules\Delivery\Domain\Entities\DownloadGrant;

/**
 * Buyer-scoped grant history query (STR-008): delegates to the grant
 * repository's buyer+entitlement read and maps entities to
 * ViewModel-safe arrays (DownloadGrant::toArray carries neither the
 * server-held object key nor the presigned URL — PRD §6.12).
 *
 * @covers STR-008
 */
final class DownloadGrantQuery implements DownloadGrantQueryInterface
{
    public function __construct(
        private readonly DownloadGrantRepositoryInterface $grants,
    ) {
    }

    public function grantsForBuyer(int $buyerId, int $entitlementId): array
    {
        return array_map(
            static fn (DownloadGrant $grant): array => $grant->toArray(),
            $this->grants->listForBuyerEntitlement($buyerId, $entitlementId),
        );
    }
}
