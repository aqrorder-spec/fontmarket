<?php

declare(strict_types=1);

namespace Modules\Delivery\Application\Queries;

use Modules\Delivery\Application\Contracts\ProductTitleQueryInterface;

/**
 * The no-DI default title query (S3-M08): null display name — the
 * filename policy falls back to the server-generated value. The real
 * wiring (DatabaseProvider) binds the database query; every existing
 * non-DI construction keeps the default behavior unchanged.
 *
 * @covers S3-M08
 */
final class NullProductTitleQuery implements ProductTitleQueryInterface
{
    public function displayNameForVersion(int $assetVersionId): ?string
    {
        return null;
    }
}
