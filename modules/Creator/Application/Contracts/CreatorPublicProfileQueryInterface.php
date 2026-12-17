<?php

declare(strict_types=1);

namespace Modules\Creator\Application\Contracts;

use Modules\Creator\Application\DTO\CreatorPublicProfile;

/**
 * Cross-module read contract: public creator/store profile by slug
 * (PRD §8.3 "Baca lintas modul dilakukan melalui Query/Read Contract";
 * REA-MAP module inventory row Creator).
 *
 * Consumers (Catalog, Search, storefront controllers) resolve the
 * implementation via `service('creatorPublicProfileQuery')` or
 * Modules\Creator\Config\Services::creatorPublicProfileQuery().
 *
 * @covers CRT-002
 */
interface CreatorPublicProfileQueryInterface
{
    /**
     * Public store profile for a slug; null when the store does not exist
     * or the owner is not an approved/visible creator (public status
     * follows approval/policy - CRT-002).
     */
    public function forSlug(string $slug): ?CreatorPublicProfile;
}
