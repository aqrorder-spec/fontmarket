<?php

declare(strict_types=1);

namespace Modules\Order\Infrastructure;

use CodeIgniter\Database\MigrationRunner;
use Config\Database;
use Config\Migrations;
use Modules\Order\Infrastructure\Repositories\DatabaseOrderItemRepository;
use Modules\Order\Infrastructure\Repositories\DatabaseOrderRepository;
use Modules\Order\Infrastructure\Repositories\DatabaseOrderStatusHistoryRepository;

/**
 * Module database provider (test/dev seam; mirrors Catalog/Search).
 *
 * Production schema management is `php spark migrate --all` (README quick
 * start; PLAN.md §3 fixed filename ordering: 2026-12-18-0700 order tables
 * — after users 0001, license_templates 0140, catalog 0200/0220 and asset
 * tables 0300 which the order FKs reference). This provider exists so the
 * test lanes can stage ONLY the Order migration set without depending on
 * other modules' branches.
 *
 * @covers PAY-001 CHK-003 CHK-004
 */
final class DatabaseProvider
{
    public const MIGRATION_NAMESPACE = 'Modules\Order';

    /**
     * Run the Order module migrations (filename order) on the default
     * connection (tests group under ENVIRONMENT=testing). Idempotent.
     */
    public static function migrate(): void
    {
        $runner = self::runner();
        $runner->setNamespace(self::MIGRATION_NAMESPACE);
        $runner->latest('tests');
    }

    /**
     * Roll the Order module migrations back to version 0 (test cleanup).
     */
    public static function regress(): void
    {
        $runner = self::runner();
        $runner->setNamespace(self::MIGRATION_NAMESPACE);
        $runner->regress(0, 'tests');
    }

    // ------------------------------------------------------------------
    // Repository factories (module-local convenience for Config\Services)
    // ------------------------------------------------------------------

    public static function orderRepository(): DatabaseOrderRepository
    {
        return new DatabaseOrderRepository(
            new \Modules\Order\Infrastructure\Models\OrderModel(),
            new \Modules\Order\Infrastructure\Models\OrderItemModel(),
            service('clock'),
        );
    }

    public static function orderItemRepository(): DatabaseOrderItemRepository
    {
        return new DatabaseOrderItemRepository(
            new \Modules\Order\Infrastructure\Models\OrderItemModel(),
            service('clock'),
        );
    }

    public static function orderStatusHistoryRepository(): DatabaseOrderStatusHistoryRepository
    {
        return new DatabaseOrderStatusHistoryRepository(
            new \Modules\Order\Infrastructure\Models\OrderStatusHistoryModel(),
            service('clock'),
        );
    }

    private static function runner(): MigrationRunner
    {
        $config          = new Migrations();
        $config->enabled = true;

        /** @var MigrationRunner $runner */
        $runner = service('migrations', $config, Database::connect(), false);

        return $runner;
    }
}
