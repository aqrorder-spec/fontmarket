<?php

declare(strict_types=1);

namespace Modules\Payment\Infrastructure;

use Modules\Payment\Application\Commands\FinalizeRefundOperation;
use Modules\Payment\Application\Commands\InitiatePayment;
use Modules\Payment\Application\Commands\ProcessRefund;
use Modules\Payment\Application\Commands\ReconcileRefunds;
use Modules\Payment\Application\Commands\ResolveRefundManually;
use Modules\Payment\Application\Commands\RetryRefundOperation;
use Modules\Payment\Application\Commands\CapturePendingPayment;
use Modules\Payment\Application\Commands\ExpireAttempts;
use Modules\Payment\Application\Commands\ProcessWebhook;
use Modules\Payment\Application\Commands\ReconcilePayments;
use Modules\Payment\Application\Commands\ResolveLateRecovery;
use Modules\Payment\Application\Commands\SettlePaymentSucceeded;
use Modules\Payment\Application\Contracts\PaymentAdminQueryInterface;
use Modules\Payment\Application\Contracts\PaymentStatusQueryInterface;
use Modules\Payment\Application\Contracts\ProviderCapabilityQueryInterface;
use Modules\Payment\Application\Queries\PaymentAdminQuery;
use Modules\Payment\Application\Queries\PaymentStatusQuery;
use Modules\Payment\Application\Queries\ProviderCapabilityQuery;
use Modules\Payment\Config\PaymentRules;
use Modules\Payment\Domain\Contracts\PaymentAttemptRepositoryInterface;
use Modules\Payment\Domain\Contracts\PaymentLateRecoveryRepositoryInterface;
use Modules\Payment\Domain\Contracts\PaymentGatewayInterface;
use Modules\Payment\Domain\Contracts\PaymentTransactionRepositoryInterface;
use Modules\Payment\Domain\Contracts\PaymentWebhookEventRepositoryInterface;
use Modules\Payment\Domain\Contracts\RefundRecoveryCaseRepositoryInterface;
use Modules\Payment\Domain\Contracts\RefundRepositoryInterface;
use Modules\Payment\Domain\Services\RefundRetryPolicy;
use Modules\Payment\Domain\Exceptions\GatewayUnavailable;
use Modules\Payment\Infrastructure\Adapters\FakePaymentGateway;
use Modules\Payment\Infrastructure\Adapters\PayPal\PayPalPaymentGateway;
use Modules\Payment\Infrastructure\Models\PaymentAttemptModel;
use Modules\Payment\Infrastructure\Models\PaymentLateRecoveryModel;
use Modules\Payment\Infrastructure\Models\PaymentTransactionModel;
use Modules\Payment\Infrastructure\Models\PaymentWebhookEventModel;
use Modules\Payment\Infrastructure\Models\RefundModel;
use Modules\Payment\Infrastructure\Models\RefundRecoveryCaseModel;
use Modules\Payment\Infrastructure\Repositories\DatabasePaymentAttemptRepository;
use Modules\Payment\Infrastructure\Repositories\DatabasePaymentLateRecoveryRepository;
use Modules\Payment\Infrastructure\Repositories\DatabasePaymentTransactionRepository;
use Modules\Payment\Infrastructure\Repositories\DatabasePaymentWebhookEventRepository;
use Modules\Payment\Infrastructure\Repositories\DatabaseRefundRepository;
use Modules\Payment\Infrastructure\Repositories\DatabaseRefundRecoveryCaseRepository;

/**
 * Infrastructure provider for the Payment module's DB-bound services
 * (PAY-001..PAY-007): models, repositories, gateway adapter, commands,
 * and queries.
 *
 * The module's Config\Services registry defers to this provider through
 * lazy factories, so no database connection is opened at registration
 * time (pre_system must stay side-effect light — ARCHITECTURE.md §2).
 *
 * Fresh instances per call: CI4 models are stateful (temp overrides,
 * validation state), while the underlying connection stays shared via
 * the configured default database group ('tests' under the testing
 * environment).
 *
 * The Order seam is resolved through OrderSeamProvider (guarded
 * class_exists bridge to the frozen Modules\Order\Config\Services
 * factories) — commands consume the Order interfaces only.
 *
 * @covers PAY-001 PAY-002 PAY-003 PAY-004 PAY-005 PAY-006 PAY-007
 */
final class DatabaseProvider
{
    // ----------------------------------------------------------------
    // Gateway adapter selection (PAY-002; DEC-006 TBD)
    // ----------------------------------------------------------------

    /**
     * Gateway adapter selection (PAY-002; DEC-006 TBD).
     *
     * MEMOIZED PER PROVIDER PER PROCESS (wave 4): the fake adapter's
     * sandbox sessions are in-memory (per-process by documented design),
     * and per-COMMAND construction made the map effectively per-command —
     * the confirm seam created a session the capture/sandbox seams could
     * never find. One instance per provider id per process restores the
     * documented posture (initiation, capture-on-return, reconciliation
     * and the sandbox page now share the same adapter state within a
     * request lifecycle). Provider SWITCHES (config change + fresh
     * resolve) select a different memoized instance; the credentials of
     * a PayPal adapter never change within a process (env is read once —
     * unchanged behavior for the credential-gate lanes).
     *
     * @var array<string, PaymentGatewayInterface>
     */
    private static array $gatewayMemo = [];

    public static function paymentGateway(): PaymentGatewayInterface
    {
        $provider = PaymentRules::provider();

        if (isset(self::$gatewayMemo[$provider])) {
            return self::$gatewayMemo[$provider];
        }

        $gateway = match ($provider) {
            FakePaymentGateway::PROVIDER_ID => new FakePaymentGateway(),
            \Modules\Payment\Infrastructure\Adapters\PayPal\PayPalPaymentGateway::PROVIDER_ID
                => \Modules\Payment\Infrastructure\Adapters\PayPal\PayPalPaymentGateway::fromEnvironment(),
            default => throw GatewayUnavailable::forProvider($provider),
        };

        return self::$gatewayMemo[$provider] = $gateway;
    }

    // ----------------------------------------------------------------
    // Models
    // ----------------------------------------------------------------

    public static function paymentAttemptModel(): PaymentAttemptModel
    {
        return new PaymentAttemptModel();
    }

    public static function paymentTransactionModel(): PaymentTransactionModel
    {
        return new PaymentTransactionModel();
    }

    public static function paymentWebhookEventModel(): PaymentWebhookEventModel
    {
        return new PaymentWebhookEventModel();
    }

    public static function refundModel(): RefundModel
    {
        return new RefundModel();
    }

    // ----------------------------------------------------------------
    // Repositories
    // ----------------------------------------------------------------

    public static function paymentAttemptRepository(): PaymentAttemptRepositoryInterface
    {
        return new DatabasePaymentAttemptRepository(self::paymentAttemptModel());
    }

    public static function paymentTransactionRepository(): PaymentTransactionRepositoryInterface
    {
        return new DatabasePaymentTransactionRepository(
            self::paymentTransactionModel(),
            service('clock'),
        );
    }

    public static function paymentWebhookEventRepository(): PaymentWebhookEventRepositoryInterface
    {
        return new DatabasePaymentWebhookEventRepository(
            self::paymentWebhookEventModel(),
            service('clock'),
        );
    }

    public static function refundRepository(): RefundRepositoryInterface
    {
        return new DatabaseRefundRepository(self::refundModel());
    }

    /**
     * P1-RF-02 follow-up (retry & recovery): the manual-reconciliation
     * case ledger behind the refund recovery workflow.
     */
    public static function refundRecoveryCaseRepository(): RefundRecoveryCaseRepositoryInterface
    {
        return new DatabaseRefundRecoveryCaseRepository(
            new RefundRecoveryCaseModel(),
        );
    }

    /**
     * F-02 (financial P0 wave): the late-payment recovery case
     * repository backing the settlement recovery outcome + the
     * payment:late-recovery workflow.
     */
    public static function paymentLateRecoveryRepository(): PaymentLateRecoveryRepositoryInterface
    {
        return new DatabasePaymentLateRecoveryRepository(
            new PaymentLateRecoveryModel(),
        );
    }

    // ----------------------------------------------------------------
    // Application commands + queries
    // ----------------------------------------------------------------

    public static function initiatePayment(): InitiatePayment
    {
        return new InitiatePayment(
            OrderSeamProvider::orderSnapshotQuery(),
            self::paymentGateway(),
            self::paymentAttemptRepository(),
            service('outbox'),
            service('auditWriter'),
            service('clock'),
        );
    }

    /**
     * Provider x currency route capability (session-17 P0 preflight
     * seam, ADR-0025): the adapter-registry-mirrored capability map —
     * 'fake' (dev/test) accepts the marketplace set (NULL row), PayPal
     * carries its own declared REST list. Capability rows live HERE,
     * beside the adapter registry they mirror: registering a new adapter
     * means declaring its capability set in the same change.
     *
     * @var array<string, list<string>|null>
     */
    private const PROVIDER_CAPABILITY = [
        FakePaymentGateway::PROVIDER_ID => null,
        PayPalPaymentGateway::PROVIDER_ID => PayPalPaymentGateway::REST_CURRENCIES,
    ];

    /**
     * Provider x currency route capability (session-17 P0 preflight
     * seam): configured provider through PaymentRules; capability sets
     * are the adapters' own declared currency lists (pure lookup — no
     * adapter instantiation, no credentials, no transport).
     */
    public static function providerCapabilityQuery(): ProviderCapabilityQueryInterface
    {
        return new ProviderCapabilityQuery(self::PROVIDER_CAPABILITY);
    }

    public static function processWebhook(): ProcessWebhook
    {
        return new ProcessWebhook(
            self::paymentGateway(),
            self::settlePaymentSucceeded(),
            OrderSeamProvider::orderSnapshotQuery(),
            OrderSeamProvider::orderStatusMutation(),
            self::paymentAttemptRepository(),
            self::paymentTransactionRepository(),
            self::paymentWebhookEventRepository(),
            self::refundRepository(),
            self::finalizeRefundOperation(),
            service('outbox'),
            service('auditWriter'),
            service('clock'),
        );
    }

    public static function processRefund(): ProcessRefund
    {
        return new ProcessRefund(
            OrderSeamProvider::orderSnapshotQuery(),
            self::paymentGateway(),
            self::paymentTransactionRepository(),
            self::refundRepository(),
            self::finalizeRefundOperation(),
            service('outbox'),
            service('auditWriter'),
            service('clock'),
        );
    }

    /**
     * THE canonical refund finalization path (P1-RF-02 follow-up, WP-4):
     * every refund terminal transition — manual settle, webhook
     * convergence, same-operation retry, provider-resource recovery —
     * flows through this one service.
     */
    public static function finalizeRefundOperation(): FinalizeRefundOperation
    {
        return new FinalizeRefundOperation(
            self::paymentTransactionRepository(),
            self::paymentWebhookEventRepository(),
            self::refundRepository(),
            self::refundRecoveryCaseRepository(),
            OrderSeamProvider::orderStatusMutation(),
            service('outbox'),
            service('auditWriter'),
            service('clock'),
        );
    }

    /**
     * P1-RF-02 follow-up (WP-1): the same-operation retry command —
     * existing refundRef in, exact replay / GET-recovery / manual case
     * out; never a new reservation. The retention policy is the
     * selected gateway's own documented capability.
     */
    public static function retryRefundOperation(): RetryRefundOperation
    {
        return new RetryRefundOperation(
            self::paymentGateway(),
            self::paymentTransactionRepository(),
            self::refundRepository(),
            self::finalizeRefundOperation(),
            self::refundRecoveryCaseRepository(),
            RefundRetryPolicy::forProvider(self::paymentGateway()->provider()),
            service('auditWriter'),
            service('clock'),
        );
    }

    /**
     * P1-RF-02 follow-up (WP-3): the OPEN-refund reconciliation scan —
     * the §3.2 state table walked over the open reservations through
     * the SAME per-operation retry path (no drift between the two).
     */
    public static function reconcileRefunds(): ReconcileRefunds
    {
        return new ReconcileRefunds(
            self::refundRepository(),
            self::refundRecoveryCaseRepository(),
            self::retryRefundOperation(),
            RefundRetryPolicy::forProvider(self::paymentGateway()->provider()),
            service('clock'),
        );
    }

    /**
     * P1-RF-02 follow-up (WP-3/WP-8): the separately authorized manual
     * resolution of a recovery case — actor + evidence captured, the
     * SAME reservation converged, never another provider refund.
     */
    public static function resolveRefundManually(): ResolveRefundManually
    {
        return new ResolveRefundManually(
            self::paymentTransactionRepository(),
            self::refundRepository(),
            self::refundRecoveryCaseRepository(),
            self::finalizeRefundOperation(),
            service('auditWriter'),
            service('clock'),
        );
    }

    public static function reconcilePayments(): ReconcilePayments
    {
        return new ReconcilePayments(
            self::paymentGateway(),
            self::settlePaymentSucceeded(),
            self::paymentAttemptRepository(),
            self::paymentTransactionRepository(),
            service('auditWriter'),
            service('clock'),
        );
    }

    /**
     * Capture-on-return command (PAY-005 wave 4): the Checkout module's
     * provider return landing resolves the order's pending attempt and
     * captures server-side through the gateway seam.
     */
    public static function capturePendingPayment(): CapturePendingPayment
    {
        return new CapturePendingPayment(
            self::paymentGateway(),
            self::settlePaymentSucceeded(),
            self::paymentAttemptRepository(),
            self::paymentTransactionRepository(),
            OrderSeamProvider::orderSnapshotQuery(),
        );
    }

    /**
     * F-02 (financial P0 wave): payment-attempt expiry for the order
     * expiry sweep — the capture window closes on both sides of the
     * order/payment boundary.
     */
    public static function expireAttempts(): ExpireAttempts
    {
        return new ExpireAttempts(
            self::paymentAttemptRepository(),
            service('auditWriter'),
            service('clock'),
        );
    }

    /**
     * F-02 (financial P0 wave): the recovery-case disposition write
     * behind `spark payment:late-recovery <id> --note ... --by ...`.
     */
    public static function resolveLateRecovery(): ResolveLateRecovery
    {
        return new ResolveLateRecovery(
            self::paymentLateRecoveryRepository(),
            service('auditWriter'),
            service('clock'),
        );
    }

    /**
     * THE shared payment-succeeded settlement protocol (session-19,
     * F-09/F-10): the single serialization point both the webhook and
     * the reconciliation settle through — attempt-row lock, canonical
     * re-read, one atomic commit, typed outcome semantics.
     */
    public static function settlePaymentSucceeded(): SettlePaymentSucceeded
    {
        return new SettlePaymentSucceeded(
            OrderSeamProvider::orderSnapshotQuery(),
            OrderSeamProvider::orderStatusMutation(),
            self::paymentAttemptRepository(),
            self::paymentTransactionRepository(),
            self::paymentLateRecoveryRepository(),
            service('outbox'),
            service('auditWriter'),
            service('clock'),
        );
    }

    public static function paymentStatusQuery(): PaymentStatusQueryInterface
    {
        return new PaymentStatusQuery(
            self::paymentAttemptRepository(),
            self::paymentTransactionRepository(),
        );
    }

    public static function paymentAdminQuery(): PaymentAdminQueryInterface
    {
        return new PaymentAdminQuery(self::paymentAttemptRepository());
    }
}
