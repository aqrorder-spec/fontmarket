<?php

declare(strict_types=1);

namespace Modules\Payment\Config;

use Modules\Payment\Application\Commands\CapturePendingPayment;
use Modules\Payment\Application\Commands\ExpireAttempts;
use Modules\Payment\Application\Commands\ProcessRefund;
use Modules\Payment\Application\Commands\ProcessWebhook;
use Modules\Payment\Application\Commands\ReconcilePayments;
use Modules\Payment\Application\Commands\ResolveLateRecovery;
use Modules\Payment\Application\Commands\ReconcileRefunds;
use Modules\Payment\Application\Commands\ResolveRefundManually;
use Modules\Payment\Application\Commands\RetryRefundOperation;
use Modules\Payment\Application\Contracts\CapturePendingPaymentInterface;
use Modules\Payment\Application\Contracts\InitiatePaymentInterface;
use Modules\Payment\Application\Contracts\PaymentAdminQueryInterface;
use Modules\Payment\Application\Contracts\PaymentStatusQueryInterface;
use Modules\Payment\Application\Contracts\ProviderCapabilityQueryInterface;
use Modules\Payment\Domain\Contracts\PaymentAttemptRepositoryInterface;
use Modules\Payment\Domain\Contracts\PaymentLateRecoveryRepositoryInterface;
use Modules\Payment\Domain\Contracts\PaymentGatewayInterface;
use Modules\Payment\Domain\Contracts\PaymentTransactionRepositoryInterface;
use Modules\Payment\Domain\Contracts\PaymentWebhookEventRepositoryInterface;
use Modules\Payment\Domain\Contracts\RefundRepositoryInterface;
use Modules\Payment\Infrastructure\DatabaseProvider;

/**
 * Payment module service registration (PAY-001..PAY-007), invoked once
 * at pre_system by app/Config/Services::registerModules().
 *
 * register() may only register shared services/factories and subscribe
 * handlers on service('eventDispatcher'). The Payment module has NO
 * inbound domain-event subscriptions (PRD §8.3 — Payment only EMITS
 * payment.* / finance.refund_* events through the outbox; Finance
 * (wave 5) and Notification subscribe to those), so register()
 * registers factories only.
 *
 * THE cross-module service names other modules resolve:
 *   - Checkout:      service('initiatePayment')      — InitiatePaymentInterface seam
 *   - Checkout:      service('capturePendingPayment') — CapturePendingPaymentInterface seam
 *                    (the provider return landing; PAY-005 wave 4)
 *   - Checkout/Order account views:
 *                    service('paymentStatusQuery')   — PaymentStatusQueryInterface seam
 *   - Admin (wave 6):service('paymentAdminQuery')   — any-scope monitor reads
 *   - webhook route: service('processWebhook')       — WebhookController
 *   - Admin (wave 6):service('processRefund')       — refund command seam
 *   - sandbox/tests: service('paymentGateway')       — adapter selection
 *
 * @covers PAY-001 PAY-002 PAY-003 PAY-004 PAY-005 PAY-006 PAY-007
 */
final class Services
{
    /** @var array<string, \Closure(): object> lazy factories by service name */
    private static array $factories = [];

    /** @var array<string, object> resolved shared instances */
    private static array $shared = [];

    public static function register(): void
    {
        self::factory(
            'paymentAttemptRepository',
            static fn (): PaymentAttemptRepositoryInterface
                => DatabaseProvider::paymentAttemptRepository(),
        );

        self::factory(
            'paymentTransactionRepository',
            static fn (): PaymentTransactionRepositoryInterface
                => DatabaseProvider::paymentTransactionRepository(),
        );

        self::factory(
            'paymentLateRecoveryRepository',
            static fn (): PaymentLateRecoveryRepositoryInterface
                => DatabaseProvider::paymentLateRecoveryRepository(),
        );

        self::factory(
            'paymentWebhookEventRepository',
            static fn (): PaymentWebhookEventRepositoryInterface
                => DatabaseProvider::paymentWebhookEventRepository(),
        );

        self::factory(
            'refundRepository',
            static fn (): RefundRepositoryInterface
                => DatabaseProvider::refundRepository(),
        );

        self::factory(
            'refundRecoveryCaseRepository',
            static fn (): \Modules\Payment\Domain\Contracts\RefundRecoveryCaseRepositoryInterface
                => DatabaseProvider::refundRecoveryCaseRepository(),
        );

        self::factory(
            'paymentGateway',
            static fn (): PaymentGatewayInterface
                => DatabaseProvider::paymentGateway(),
        );

        self::factory(
            'providerCapabilityQuery',
            static fn (): ProviderCapabilityQueryInterface
                => DatabaseProvider::providerCapabilityQuery(),
        );

        self::factory(
            'initiatePayment',
            static fn (): InitiatePaymentInterface
                => DatabaseProvider::initiatePayment(),
        );

        self::factory(
            'processWebhook',
            static fn (): ProcessWebhook
                => DatabaseProvider::processWebhook(),
        );

        self::factory(
            'processRefund',
            static fn (): ProcessRefund
                => DatabaseProvider::processRefund(),
        );

        self::factory(
            'retryRefundOperation',
            static fn (): RetryRefundOperation
                => DatabaseProvider::retryRefundOperation(),
        );

        self::factory(
            'reconcileRefunds',
            static fn (): ReconcileRefunds
                => DatabaseProvider::reconcileRefunds(),
        );

        self::factory(
            'resolveRefundManually',
            static fn (): ResolveRefundManually
                => DatabaseProvider::resolveRefundManually(),
        );

        self::factory(
            'reconcilePayments',
            static fn (): ReconcilePayments
                => DatabaseProvider::reconcilePayments(),
        );

        self::factory(
            'expireAttempts',
            static fn (): ExpireAttempts
                => DatabaseProvider::expireAttempts(),
        );

        self::factory(
            'resolveLateRecovery',
            static fn (): ResolveLateRecovery
                => DatabaseProvider::resolveLateRecovery(),
        );

        self::factory(
            'capturePendingPayment',
            static fn (): CapturePendingPaymentInterface
                => DatabaseProvider::capturePendingPayment(),
        );

        self::factory(
            'paymentStatusQuery',
            static fn (): PaymentStatusQueryInterface
                => DatabaseProvider::paymentStatusQuery(),
        );

        self::factory(
            'paymentAdminQuery',
            static fn (): PaymentAdminQueryInterface
                => DatabaseProvider::paymentAdminQuery(),
        );
    }

    // ----------------------------------------------------------------
    // Module services (lazy factories; CI4 'services' alias resolves
    // service('initiatePayment') / service('paymentStatusQuery') / etc.)
    // ----------------------------------------------------------------

    public static function paymentAttemptRepository(bool $fresh = false): PaymentAttemptRepositoryInterface
    {
        return self::resolve('paymentAttemptRepository', PaymentAttemptRepositoryInterface::class, $fresh);
    }

    public static function paymentTransactionRepository(bool $fresh = false): PaymentTransactionRepositoryInterface
    {
        return self::resolve('paymentTransactionRepository', PaymentTransactionRepositoryInterface::class, $fresh);
    }

    public static function expireAttempts(bool $fresh = false): ExpireAttempts
    {
        return self::resolve('expireAttempts', ExpireAttempts::class, $fresh);
    }

    public static function resolveLateRecovery(bool $fresh = false): ResolveLateRecovery
    {
        return self::resolve('resolveLateRecovery', ResolveLateRecovery::class, $fresh);
    }

    public static function paymentLateRecoveryRepository(bool $fresh = false): PaymentLateRecoveryRepositoryInterface
    {
        return self::resolve('paymentLateRecoveryRepository', PaymentLateRecoveryRepositoryInterface::class, $fresh);
    }

    public static function paymentWebhookEventRepository(bool $fresh = false): PaymentWebhookEventRepositoryInterface
    {
        return self::resolve('paymentWebhookEventRepository', PaymentWebhookEventRepositoryInterface::class, $fresh);
    }

    public static function refundRepository(bool $fresh = false): RefundRepositoryInterface
    {
        return self::resolve('refundRepository', RefundRepositoryInterface::class, $fresh);
    }

    /** Refund recovery-case repository seam (P1-RF-02 follow-up). */
    public static function refundRecoveryCaseRepository(bool $fresh = false): \Modules\Payment\Domain\Contracts\RefundRecoveryCaseRepositoryInterface
    {
        return self::resolve('refundRecoveryCaseRepository', \Modules\Payment\Domain\Contracts\RefundRecoveryCaseRepositoryInterface::class, $fresh);
    }

    /** Gateway adapter (Config/env-selected; DEC-006 TBD). */
    public static function paymentGateway(bool $fresh = false): PaymentGatewayInterface
    {
        return self::resolve('paymentGateway', PaymentGatewayInterface::class, $fresh);
    }

    /**
     * Cross-module capability seam (Checkout preflight; PAY-002,
     * session-17 P0): provider x currency route viability BEFORE order
     * placement — no provider call, no credential requirement.
     */
    public static function providerCapabilityQuery(bool $fresh = false): ProviderCapabilityQueryInterface
    {
        return self::resolve('providerCapabilityQuery', ProviderCapabilityQueryInterface::class, $fresh);
    }

    /**
     * Cross-module initiation command seam (Checkout; PAY-001/PAY-002).
     */
    public static function initiatePayment(bool $fresh = false): InitiatePaymentInterface
    {
        return self::resolve('initiatePayment', InitiatePaymentInterface::class, $fresh);
    }

    /** Webhook processing command (webhook route; PAY-003/PAY-004). */
    public static function processWebhook(bool $fresh = false): ProcessWebhook
    {
        return self::resolve('processWebhook', ProcessWebhook::class, $fresh);
    }

    /** Refund command seam (Admin surface, wave 6; PAY-007). */
    public static function processRefund(bool $fresh = false): ProcessRefund
    {
        return self::resolve('processRefund', ProcessRefund::class, $fresh);
    }

    /**
     * Same-operation refund retry seam (P1-RF-02 follow-up; the
     * payment:retry-refund CLI + future Admin surface). Existing
     * refundRef in — never a new reservation.
     */
    public static function retryRefundOperation(bool $fresh = false): RetryRefundOperation
    {
        return self::resolve('retryRefundOperation', RetryRefundOperation::class, $fresh);
    }

    /** OPEN-refund reconciliation scan seam (payment:reconcile-refunds CLI). */
    public static function reconcileRefunds(bool $fresh = false): ReconcileRefunds
    {
        return self::resolve('reconcileRefunds', ReconcileRefunds::class, $fresh);
    }

    /** Manual recovery-case resolution seam (payment:resolve-refund CLI). */
    public static function resolveRefundManually(bool $fresh = false): ResolveRefundManually
    {
        return self::resolve('resolveRefundManually', ResolveRefundManually::class, $fresh);
    }

    /** Reconciliation command (spark payment:reconcile; PAY-006). */
    public static function reconcilePayments(bool $fresh = false): ReconcilePayments
    {
        return self::resolve('reconcilePayments', ReconcilePayments::class, $fresh);
    }

    /**
     * Cross-module capture-on-return command seam (Checkout return
     * landing; PAY-005 wave 4).
     */
    public static function capturePendingPayment(bool $fresh = false): CapturePendingPaymentInterface
    {
        return self::resolve('capturePendingPayment', CapturePendingPaymentInterface::class, $fresh);
    }

    /**
     * Cross-module status read seam (buyer landing/account views; PAY-005).
     */
    public static function paymentStatusQuery(bool $fresh = false): PaymentStatusQueryInterface
    {
        return self::resolve('paymentStatusQuery', PaymentStatusQueryInterface::class, $fresh);
    }

    /**
     * Any-scope attempt monitor reads (Admin surface, wave 6; PAY-006).
     */
    public static function paymentAdminQuery(bool $fresh = false): PaymentAdminQueryInterface
    {
        return self::resolve('paymentAdminQuery', PaymentAdminQueryInterface::class, $fresh);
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
