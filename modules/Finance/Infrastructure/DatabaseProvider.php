<?php

declare(strict_types=1);

namespace Modules\Finance\Infrastructure;

use CodeIgniter\Database\MigrationRunner;
use Config\Database;
use Config\Migrations;
use Modules\Finance\Application\Commands\ApprovePayout;
use Modules\Finance\Application\Commands\GenerateCreatorStatement;
use Modules\Finance\Application\Commands\ProcessPayout;
use Modules\Finance\Application\Commands\ReconcilePayouts;
use Modules\Finance\Application\Commands\RecordOrderSettlement;
use Modules\Finance\Application\Commands\RecordRefundAdjustment;
use Modules\Finance\Application\Commands\RequestPayout;
use Modules\Finance\Application\Queries\CreatorStatementQuery;
use Modules\Finance\Application\Queries\FinanceOverviewQuery;
use Modules\Finance\Application\Queries\PayableQuery;
use Modules\Finance\Infrastructure\Repositories\DatabaseCommissionRuleRepository;
use Modules\Finance\Infrastructure\Repositories\DatabaseCreatorStatementRepository;
use Modules\Finance\Infrastructure\Repositories\DatabaseLedgerAccountRepository;
use Modules\Finance\Infrastructure\Repositories\DatabaseLedgerEntryRepository;
use Modules\Finance\Infrastructure\Repositories\DatabaseRefundAllocationRepository;
use Modules\Finance\Infrastructure\Repositories\DatabaseLedgerTransactionRepository;
use Modules\Finance\Infrastructure\Repositories\DatabasePayoutReconciliationItemRepository;
use Modules\Finance\Infrastructure\Repositories\DatabasePayoutRequestRepository;
use Modules\Finance\Infrastructure\Repositories\DatabasePayoutTransactionRepository;

/**
 * Finance module database provider (test/dev seam; mirrors Order).
 *
 * Production schema management is `php spark migrate --all` (PLAN §3 fixed
 * filename ordering: 2026-12-18-1100 finance tables — after users 0001,
 * catalog 0200, license 0220, order 0700 which the FKs reference). This
 * provider exists so the test lanes can stage ONLY the Finance migration
 * set without depending on other modules' branches.
 *
 * @covers FIN-001 FIN-002 FIN-003 FIN-004 FIN-005 FIN-006
 */
final class DatabaseProvider
{
    public const MIGRATION_NAMESPACE = 'Modules\Finance';

    /**
     * Run the Finance module migrations (filename order) on the default
     * connection (tests group under ENVIRONMENT=testing). Idempotent.
     */
    public static function migrate(): void
    {
        $runner = self::runner();
        $runner->setNamespace(self::MIGRATION_NAMESPACE);
        $runner->latest('tests');
    }

    /**
     * Roll the Finance module migrations back to version 0 (test cleanup).
     */
    public static function regress(): void
    {
        $runner = self::runner();
        $runner->setNamespace(self::MIGRATION_NAMESPACE);
        $runner->regress(0, 'tests');
    }

    // ------------------------------------------------------------------
    // Repository/query/command factories (module-local convenience for
    // Config\Services)
    // ------------------------------------------------------------------

    public static function commissionRuleRepository(): DatabaseCommissionRuleRepository
    {
        return new DatabaseCommissionRuleRepository(
            new \Modules\Finance\Infrastructure\Models\CommissionRuleModel(),
            service('clock'),
        );
    }

    public static function ledgerAccountRepository(): DatabaseLedgerAccountRepository
    {
        return new DatabaseLedgerAccountRepository(
            new \Modules\Finance\Infrastructure\Models\LedgerAccountModel(),
            service('clock'),
        );
    }

    public static function ledgerTransactionRepository(): DatabaseLedgerTransactionRepository
    {
        return new DatabaseLedgerTransactionRepository(
            new \Modules\Finance\Infrastructure\Models\LedgerTransactionModel(),
            new \Modules\Finance\Infrastructure\Models\LedgerEntryModel(),
            service('clock'),
        );
    }

    public static function ledgerEntryRepository(): DatabaseLedgerEntryRepository
    {
        return new DatabaseLedgerEntryRepository(
            new \Modules\Finance\Infrastructure\Models\LedgerEntryModel(),
            service('clock'),
        );
    }

    public static function refundAllocationRepository(): DatabaseRefundAllocationRepository
    {
        return new DatabaseRefundAllocationRepository(
            new \Modules\Finance\Infrastructure\Models\RefundAllocationModel(),
            new \Modules\Finance\Infrastructure\Models\RefundAllocationCreatorModel(),
            service('clock'),
        );
    }

    public static function creatorStatementRepository(): DatabaseCreatorStatementRepository
    {
        return new DatabaseCreatorStatementRepository(
            new \Modules\Finance\Infrastructure\Models\CreatorStatementModel(),
            service('clock'),
        );
    }

    public static function payoutRequestRepository(): DatabasePayoutRequestRepository
    {
        return new DatabasePayoutRequestRepository(
            new \Modules\Finance\Infrastructure\Models\PayoutRequestModel(),
            service('clock'),
        );
    }

    public static function payoutTransactionRepository(): DatabasePayoutTransactionRepository
    {
        return new DatabasePayoutTransactionRepository(
            new \Modules\Finance\Infrastructure\Models\PayoutTransactionModel(),
            service('clock'),
        );
    }

    public static function payoutReconciliationItemRepository(): DatabasePayoutReconciliationItemRepository
    {
        return new DatabasePayoutReconciliationItemRepository(
            new \Modules\Finance\Infrastructure\Models\PayoutReconciliationItemModel(),
            service('clock'),
        );
    }

    // ------------------------------------------------------------------
    // Application service factories
    // ------------------------------------------------------------------

    public static function recordOrderSettlement(): RecordOrderSettlement
    {
        return new RecordOrderSettlement(
            (new OrderSnapshotProvider())->orderSnapshotQuery(),
            self::commissionRuleRepository(),
            self::ledgerAccountRepository(),
            self::ledgerTransactionRepository(),
            service('auditWriter'),
            service('clock'),
        );
    }

    public static function recordRefundAdjustment(): RecordRefundAdjustment
    {
        return new RecordRefundAdjustment(
            (new OrderSnapshotProvider())->orderSnapshotQuery(),
            self::ledgerAccountRepository(),
            self::ledgerTransactionRepository(),
            self::refundAllocationRepository(),
            service('auditWriter'),
            service('clock'),
        );
    }

    public static function requestPayout(): RequestPayout
    {
        return new RequestPayout(
            self::payoutRequestRepository(),
            new PayableQuery(self::ledgerEntryRepository(), self::payoutRequestRepository()),
            self::ledgerAccountRepository(),
            service('outbox'),
            service('auditWriter'),
            service('clock'),
        );
    }

    public static function approvePayout(): ApprovePayout
    {
        return new ApprovePayout(
            self::payoutRequestRepository(),
            service('auditWriter'),
            service('clock'),
        );
    }

    public static function processPayout(): ProcessPayout
    {
        return new ProcessPayout(
            self::payoutRequestRepository(),
            self::payoutTransactionRepository(),
            self::ledgerAccountRepository(),
            self::ledgerTransactionRepository(),
            self::ledgerEntryRepository(),
            service('outbox'),
            service('auditWriter'),
            service('clock'),
        );
    }

    public static function reconcilePayouts(): ReconcilePayouts
    {
        return new ReconcilePayouts(
            self::payoutTransactionRepository(),
            self::payoutReconciliationItemRepository(),
            service('clock'),
        );
    }

    public static function generateCreatorStatement(): GenerateCreatorStatement
    {
        return new GenerateCreatorStatement(
            self::ledgerEntryRepository(),
            self::creatorStatementRepository(),
            service('clock'),
        );
    }

    public static function creatorStatementQuery(): CreatorStatementQuery
    {
        return new CreatorStatementQuery(self::creatorStatementRepository());
    }

    public static function payableQuery(): PayableQuery
    {
        return new PayableQuery(self::ledgerEntryRepository());
    }

    public static function financeOverviewQuery(): FinanceOverviewQuery
    {
        return new FinanceOverviewQuery(
            self::ledgerTransactionRepository(),
            self::ledgerEntryRepository(),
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
