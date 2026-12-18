<?php

declare(strict_types=1);

namespace Modules\Finance\Config;

use Common\Events\DomainEvent;
use Throwable;

/**
 * Finance module service registration (FIN-001..006), invoked once at
 * pre_system by app/Config\Services::registerModules().
 *
 * register() may only register shared services/factories and subscribe
 * handlers on service('eventDispatcher') (Identity/Search/License pattern).
 *
 * Domain-event subscriptions (PRD §8.3/§8.4 — ledger projection flows):
 *   order.paid             → RecordOrderSettlement   (FIN-001/002)
 *   finance.refund_processed → RecordRefundAdjustment (FIN-002; emitted by
 *                             the Payment module with payload refund_ref /
 *                             order_id / amount_minor / currency)
 *
 * Both subscriptions run post-commit via the outbox processor and are
 * IDEMPOTENT (one settlement per (order, kind); one adjustment per
 * (refund_ref, kind) — invariant 6). Handlers NEVER break the dispatching
 * (Order/Payment) module — failures degrade to logged retries (manual
 * replay: re-emit or reconcile via spark once Order history is intact).
 *
 * Emitted events (Notification module reconciliation points):
 *   'finance.payout_requested'  (payload payout_ref, creator_id, amount_minor, currency)
 *   'finance.payout_completed'  (payload payout_ref, creator_id, amount_minor,
 *                                currency, provider_ref|null)
 *
 * @covers FIN-001 FIN-002 FIN-003 FIN-004 FIN-005 FIN-006
 */
final class Services
{
    /** @var array<string, \Closure(): object> lazy factories by service name */
    private static array $factories = [];

    /** @var array<string, object> resolved shared instances */
    private static array $shared = [];

    public static function register(): void
    {
        // ------------------------------------------------------------
        // Repositories (ledger repos are append-only by interface design)
        // ------------------------------------------------------------
        self::factory(
            'commissionRuleRepository',
            static fn (): \Modules\Finance\Domain\Contracts\CommissionRuleRepositoryInterface
                => \Modules\Finance\Infrastructure\DatabaseProvider::commissionRuleRepository(),
        );
        self::factory(
            'ledgerAccountRepository',
            static fn (): \Modules\Finance\Domain\Contracts\LedgerAccountRepositoryInterface
                => \Modules\Finance\Infrastructure\DatabaseProvider::ledgerAccountRepository(),
        );
        self::factory(
            'ledgerTransactionRepository',
            static fn (): \Modules\Finance\Domain\Contracts\LedgerTransactionRepositoryInterface
                => \Modules\Finance\Infrastructure\DatabaseProvider::ledgerTransactionRepository(),
        );
        self::factory(
            'ledgerEntryRepository',
            static fn (): \Modules\Finance\Domain\Contracts\LedgerEntryRepositoryInterface
                => \Modules\Finance\Infrastructure\DatabaseProvider::ledgerEntryRepository(),
        );
        self::factory(
            'creatorStatementRepository',
            static fn (): \Modules\Finance\Domain\Contracts\CreatorStatementRepositoryInterface
                => \Modules\Finance\Infrastructure\DatabaseProvider::creatorStatementRepository(),
        );
        self::factory(
            'payoutRequestRepository',
            static fn (): \Modules\Finance\Domain\Contracts\PayoutRequestRepositoryInterface
                => \Modules\Finance\Infrastructure\DatabaseProvider::payoutRequestRepository(),
        );
        self::factory(
            'payoutTransactionRepository',
            static fn (): \Modules\Finance\Domain\Contracts\PayoutTransactionRepositoryInterface
                => \Modules\Finance\Infrastructure\DatabaseProvider::payoutTransactionRepository(),
        );
        self::factory(
            'payoutReconciliationItemRepository',
            static fn (): \Modules\Finance\Domain\Contracts\PayoutReconciliationItemRepositoryInterface
                => \Modules\Finance\Infrastructure\DatabaseProvider::payoutReconciliationItemRepository(),
        );

        // ------------------------------------------------------------
        // Application commands + queries
        // ------------------------------------------------------------
        self::factory(
            'recordOrderSettlement',
            static fn (): \Modules\Finance\Application\Commands\RecordOrderSettlement
                => \Modules\Finance\Infrastructure\DatabaseProvider::recordOrderSettlement(),
        );
        self::factory(
            'recordRefundAdjustment',
            static fn (): \Modules\Finance\Application\Commands\RecordRefundAdjustment
                => \Modules\Finance\Infrastructure\DatabaseProvider::recordRefundAdjustment(),
        );
        self::factory(
            'requestPayout',
            static fn (): \Modules\Finance\Application\Commands\RequestPayout
                => \Modules\Finance\Infrastructure\DatabaseProvider::requestPayout(),
        );
        self::factory(
            'approvePayout',
            static fn (): \Modules\Finance\Application\Commands\ApprovePayout
                => \Modules\Finance\Infrastructure\DatabaseProvider::approvePayout(),
        );
        self::factory(
            'processPayout',
            static fn (): \Modules\Finance\Application\Commands\ProcessPayout
                => \Modules\Finance\Infrastructure\DatabaseProvider::processPayout(),
        );
        self::factory(
            'reconcilePayouts',
            static fn (): \Modules\Finance\Application\Commands\ReconcilePayouts
                => \Modules\Finance\Infrastructure\DatabaseProvider::reconcilePayouts(),
        );
        self::factory(
            'generateCreatorStatement',
            static fn (): \Modules\Finance\Application\Commands\GenerateCreatorStatement
                => \Modules\Finance\Infrastructure\DatabaseProvider::generateCreatorStatement(),
        );
        self::factory(
            'creatorStatementQuery',
            static fn (): \Modules\Finance\Application\Contracts\CreatorStatementQueryInterface
                => \Modules\Finance\Infrastructure\DatabaseProvider::creatorStatementQuery(),
        );
        self::factory(
            'payableQuery',
            static fn (): \Modules\Finance\Application\Contracts\PayableQueryInterface
                => \Modules\Finance\Infrastructure\DatabaseProvider::payableQuery(),
        );
        self::factory(
            'financeOverviewQuery',
            static fn (): \Modules\Finance\Application\Contracts\FinanceOverviewQueryInterface
                => \Modules\Finance\Infrastructure\DatabaseProvider::financeOverviewQuery(),
        );

        // ------------------------------------------------------------
        // Domain-event subscriptions (append-only ledger projections)
        // ------------------------------------------------------------

        $settlementHandler = static function (DomainEvent $event): void {
            $payload = $event->payload();
            $orderId = (int) ($payload['order_id'] ?? 0);

            if ($orderId <= 0) {
                log_message('error', '[finance] order.paid event without order_id (dropped).');

                return;
            }

            try {
                // Idempotent: an already-recorded settlement per
                // (order_id, 'order_settlement') returns 0 safely.
                self::recordOrderSettlement()->handle($orderId);
            } catch (Throwable $failure) {
                // Never break the dispatching (Payment/Order) module;
                // eventual consistency is reconciled by the manual replay /
                // audit trail once the failure cause is fixed.
                log_message(
                    'error',
                    '[finance] settlement failed for order#{id}: {msg}',
                    ['id' => $orderId, 'msg' => $failure->getMessage()],
                );
            }
        };

        $refundHandler = static function (DomainEvent $event): void {
            $payload      = $event->payload();
            $refundRef    = (string) ($payload['refund_ref'] ?? '');
            $orderId      = (int) ($payload['order_id'] ?? 0);
            $amountMinor  = (int) ($payload['amount_minor'] ?? 0);
            $currency     = (string) ($payload['currency'] ?? '');

            if ($refundRef === '' || $orderId <= 0 || $amountMinor <= 0 || $currency === '') {
                log_message('error', '[finance] finance.refund_processed event without a complete payload (dropped).');

                return;
            }

            try {
                // Idempotent: an already-recorded adjustment per
                // (refund_ref, 'refund_adjustment') returns 0 safely.
                self::recordRefundAdjustment()->handle($refundRef, $orderId, $amountMinor, $currency);
            } catch (Throwable $failure) {
                // Never break the dispatching (Payment) module; replay
                // guidance mirrors the settlement handler above.
                log_message(
                    'error',
                    '[finance] refund adjustment failed for {ref}: {msg}',
                    ['ref' => $refundRef, 'msg' => $failure->getMessage()],
                );
            }
        };

        service('eventDispatcher')->subscribe('order.paid', $settlementHandler);
        service('eventDispatcher')->subscribe('finance.refund_processed', $refundHandler);
    }

    // ----------------------------------------------------------------
    // Module services (lazy factories; CI4 'services' alias resolves
    // service('ledgerTransactionRepository') etc. here)
    // ----------------------------------------------------------------

    public static function commissionRuleRepository(bool $fresh = false): \Modules\Finance\Domain\Contracts\CommissionRuleRepositoryInterface
    {
        return self::resolve('commissionRuleRepository', \Modules\Finance\Domain\Contracts\CommissionRuleRepositoryInterface::class, $fresh);
    }

    public static function ledgerAccountRepository(bool $fresh = false): \Modules\Finance\Domain\Contracts\LedgerAccountRepositoryInterface
    {
        return self::resolve('ledgerAccountRepository', \Modules\Finance\Domain\Contracts\LedgerAccountRepositoryInterface::class, $fresh);
    }

    public static function ledgerTransactionRepository(bool $fresh = false): \Modules\Finance\Domain\Contracts\LedgerTransactionRepositoryInterface
    {
        return self::resolve('ledgerTransactionRepository', \Modules\Finance\Domain\Contracts\LedgerTransactionRepositoryInterface::class, $fresh);
    }

    public static function ledgerEntryRepository(bool $fresh = false): \Modules\Finance\Domain\Contracts\LedgerEntryRepositoryInterface
    {
        return self::resolve('ledgerEntryRepository', \Modules\Finance\Domain\Contracts\LedgerEntryRepositoryInterface::class, $fresh);
    }

    public static function creatorStatementRepository(bool $fresh = false): \Modules\Finance\Domain\Contracts\CreatorStatementRepositoryInterface
    {
        return self::resolve('creatorStatementRepository', \Modules\Finance\Domain\Contracts\CreatorStatementRepositoryInterface::class, $fresh);
    }

    public static function payoutRequestRepository(bool $fresh = false): \Modules\Finance\Domain\Contracts\PayoutRequestRepositoryInterface
    {
        return self::resolve('payoutRequestRepository', \Modules\Finance\Domain\Contracts\PayoutRequestRepositoryInterface::class, $fresh);
    }

    public static function payoutTransactionRepository(bool $fresh = false): \Modules\Finance\Domain\Contracts\PayoutTransactionRepositoryInterface
    {
        return self::resolve('payoutTransactionRepository', \Modules\Finance\Domain\Contracts\PayoutTransactionRepositoryInterface::class, $fresh);
    }

    public static function payoutReconciliationItemRepository(bool $fresh = false): \Modules\Finance\Domain\Contracts\PayoutReconciliationItemRepositoryInterface
    {
        return self::resolve('payoutReconciliationItemRepository', \Modules\Finance\Domain\Contracts\PayoutReconciliationItemRepositoryInterface::class, $fresh);
    }

    /** Ledger settlement command (order.paid handler; FIN-001/002). */
    public static function recordOrderSettlement(bool $fresh = false): \Modules\Finance\Application\Commands\RecordOrderSettlement
    {
        return self::resolve('recordOrderSettlement', \Modules\Finance\Application\Commands\RecordOrderSettlement::class, $fresh);
    }

    /** Refund adjustment command (finance.refund_processed handler; FIN-002). */
    public static function recordRefundAdjustment(bool $fresh = false): \Modules\Finance\Application\Commands\RecordRefundAdjustment
    {
        return self::resolve('recordRefundAdjustment', \Modules\Finance\Application\Commands\RecordRefundAdjustment::class, $fresh);
    }

    /** Payout request command (FIN-004; invariant 10 gate). */
    public static function requestPayout(bool $fresh = false): \Modules\Finance\Application\Commands\RequestPayout
    {
        return self::resolve('requestPayout', \Modules\Finance\Application\Commands\RequestPayout::class, $fresh);
    }

    /** Payout approval command (FIN-004/005; FINANCE_PAYOUTS_APPROVE). */
    public static function approvePayout(bool $fresh = false): \Modules\Finance\Application\Commands\ApprovePayout
    {
        return self::resolve('approvePayout', \Modules\Finance\Application\Commands\ApprovePayout::class, $fresh);
    }

    /** Payout processing command (FIN-005; fake provider DEC-006/011). */
    public static function processPayout(bool $fresh = false): \Modules\Finance\Application\Commands\ProcessPayout
    {
        return self::resolve('processPayout', \Modules\Finance\Application\Commands\ProcessPayout::class, $fresh);
    }

    /** Payout reconciliation command (FIN-006; spark finance:reconcile-payouts). */
    public static function reconcilePayouts(bool $fresh = false): \Modules\Finance\Application\Commands\ReconcilePayouts
    {
        return self::resolve('reconcilePayouts', \Modules\Finance\Application\Commands\ReconcilePayouts::class, $fresh);
    }

    /** Statement generation command (FIN-003; spark finance:generate-statement). */
    public static function generateCreatorStatement(bool $fresh = false): \Modules\Finance\Application\Commands\GenerateCreatorStatement
    {
        return self::resolve('generateCreatorStatement', \Modules\Finance\Application\Commands\GenerateCreatorStatement::class, $fresh);
    }

    /** Creator-scoped statement read seam (FIN-003). */
    public static function creatorStatementQuery(bool $fresh = false): \Modules\Finance\Application\Contracts\CreatorStatementQueryInterface
    {
        return self::resolve('creatorStatementQuery', \Modules\Finance\Application\Contracts\CreatorStatementQueryInterface::class, $fresh);
    }

    /** Payable computation seam (FIN-004; invariant 10 basis). */
    public static function payableQuery(bool $fresh = false): \Modules\Finance\Application\Contracts\PayableQueryInterface
    {
        return self::resolve('payableQuery', \Modules\Finance\Application\Contracts\PayableQueryInterface::class, $fresh);
    }

    /** Platform-wide finance overview seam (FIN-003; caller gates FINANCE_LEDGER_READ). */
    public static function financeOverviewQuery(bool $fresh = false): \Modules\Finance\Application\Contracts\FinanceOverviewQueryInterface
    {
        return self::resolve('financeOverviewQuery', \Modules\Finance\Application\Contracts\FinanceOverviewQueryInterface::class, $fresh);
    }

    // ----------------------------------------------------------------

    private static function factory(string $name, \Closure $make): void
    {
        self::$factories[$name] = $make;
    }

    private static function resolve(string $name, string $expected, bool $fresh): object
    {
        if ($fresh) {
            unset(self::$shared[$name]);
        }

        if (! isset(self::$shared[$name])) {
            $make = self::$factories[$name] ?? null;

            if ($make === null) {
                throw new \RuntimeException(sprintf('Service "%s" is not registered.', $name));
            }

            self::$shared[$name] = $make();
        }

        $service = self::$shared[$name];

        if (! $service instanceof $expected) {
            throw new \RuntimeException(sprintf('Service "%s" does not implement %s.', $name, $expected));
        }

        return $service;
    }
}
