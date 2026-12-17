<?php

declare(strict_types=1);

namespace Modules\Creator\Application\Queries;

use Modules\Creator\Application\Contracts\CreatorPublicProfileQueryInterface;
use Modules\Creator\Application\DTO\CreatorPublicProfile;
use Modules\Creator\Domain\Contracts\CreatorStoreRepositoryInterface;

/**
 * Cross-module read implementation: public creator/store profile by slug
 * (PRD §8.3, CRT-002). Resolved as shared service
 * `service('creatorPublicProfileQuery')`.
 *
 * One bounded query, explicit projection, no render-path side effects
 * (PRD §27.2/§27.3).
 *
 * @covers CRT-002
 */
final class CreatorPublicProfileQuery implements CreatorPublicProfileQueryInterface
{
    public function __construct(private readonly CreatorStoreRepositoryInterface $stores)
    {
    }

    public function forSlug(string $slug): ?CreatorPublicProfile
    {
        $row = $this->stores->findPublicBySlug($slug);

        return $row === null ? null : CreatorPublicProfile::fromRow($row);
    }
}
