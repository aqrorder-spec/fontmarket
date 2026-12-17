<?php

declare(strict_types=1);

namespace Modules\Search\Infrastructure;

use Common\Contracts\OutboxInterface;
use Common\Time\Clock;
use Modules\Search\Application\Contracts\SearchQueryInterface;
use Modules\Search\Application\Queries\SearchProductsQuery;
use Modules\Search\Domain\Contracts\SearchAdapterInterface;
use Modules\Search\Infrastructure\Adapters\MySqlFulltextSearchAdapter;
use Modules\Search\Infrastructure\Repositories\PublishedProductProjection;

/**
 * Infrastructure provider for the Search module's DB-bound services
 * (SRC-001; License-module DatabaseProvider pattern).
 *
 * The module's Config/Services registry defers to this provider through
 * lazy factories, so no database connection is opened at registration
 * time (pre_system stays side-effect light).
 *
 * Fresh instances per call: the shared-kernel outbox/clock services are
 * resolved by the module registrar instead.
 *
 * @covers SRC-001 SRC-004 SRC-005
 */
final class DatabaseProvider
{
    public static function publishedProductProjection(): PublishedProductProjection
    {
        return new PublishedProductProjection(db());
    }

    public static function searchAdapter(): SearchAdapterInterface
    {
        return new MySqlFulltextSearchAdapter(db(), self::publishedProductProjection());
    }

    public static function searchQuery(): SearchQueryInterface
    {
        $outbox = service('outbox');
        $clock  = service('clock');

        assert($outbox instanceof OutboxInterface);
        assert($clock instanceof Clock);

        return new SearchProductsQuery(
            self::searchAdapter(),
            $outbox,
            $clock,
        );
    }
}
