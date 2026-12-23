<?php

declare(strict_types=1);

namespace Modules\Checkout\Infrastructure;

use Modules\Payment\Application\Contracts\CapturePendingPaymentInterface;
use Modules\Payment\Application\Contracts\InitiatePaymentInterface;
use Modules\Payment\Application\Contracts\PaymentStatusQueryInterface;
use Modules\Payment\Application\Contracts\ProviderCapabilityQueryInterface;

/**
 * Payment seam resolver for Checkout (CHK-004 handoff; PAY-001/PAY-002
 * consumed): one guarded bridge to the frozen cross-module contracts
 * (Modules\Payment\Application\Contracts\{InitiatePaymentInterface,
 * PaymentStatusQueryInterface}) that the Payment module registers as the
 * services `initiatePayment` + `paymentStatusQuery` under
 * Modules\Payment\Config\Services (the License module's part-3
 * OrderSnapshotProvider is the pattern source — mirrored exactly, with
 * BOTH factories guarded).
 *
 * The class_exists + method_exists guard exists because the Payment
 * module merges in the SAME wave as Checkout and may be absent at
 * bootstrap time (parallel-wave safety); the frozen seam files ship
 * beforehand, the implementation does not. Until the Payment module is
 * merged, confirm-time payment initiation and order-scoped status reads
 * fail with the descriptive RuntimeException below — exactly the
 * parallel-wave posture required of this branch.
 *
 * PHP-level coupling is exactly this file: everything else in Checkout
 * consumes the interfaces only.
 *
 * @covers CHK-004
 */
final class PaymentProvider
{
    /** Payment module services registrar (wave-8 parallel sibling). */
    private const PAYMENT_SERVICES = 'Modules\\Payment\\Config\\Services';

    public static function initiatePayment(): InitiatePaymentInterface
    {
        self::assertPaymentServicesRegistered();

        /** @var InitiatePaymentInterface $initiation */
        $initiation = \Modules\Payment\Config\Services::initiatePayment();

        return $initiation;
    }

    /**
     * Capture-on-return seam (PAY-005 wave 4): the provider return
     * landing resolves the order's pending attempt and captures
     * server-side through the Payment module's command.
     */
    public static function capturePendingPayment(): CapturePendingPaymentInterface
    {
        self::assertPaymentServicesRegistered();

        /** @var CapturePendingPaymentInterface $capture */
        $capture = \Modules\Payment\Config\Services::capturePendingPayment();

        return $capture;
    }

    public static function paymentStatusQuery(): PaymentStatusQueryInterface
    {
        self::assertPaymentServicesRegistered();

        /** @var PaymentStatusQueryInterface $query */
        $query = \Modules\Payment\Config\Services::paymentStatusQuery();

        return $query;
    }

    /**
     * Provider x currency capability seam (session-17 P0 preflight):
     * resolves the Payment module's route-capability query so the
     * confirm use case can refuse an unsupported payment route BEFORE
     * placing any order (same guarded-bridge pattern as the other two
     * factories; capability rules stay inside the Payment module).
     */
    public static function providerCapabilityQuery(): ProviderCapabilityQueryInterface
    {
        self::assertPaymentServicesRegistered();

        /** @var ProviderCapabilityQueryInterface $capability */
        $capability = \Modules\Payment\Config\Services::providerCapabilityQuery();

        return $capability;
    }

    /**
     * True when the Payment module's services registrar is installed.
     * Resolving the session READ path stays possible before the Payment
     * module merges (payment status only resolves for sessions that have
     * an order — see CheckoutSessionQuery's lazy closure).
     */
    public static function paymentModuleInstalled(): bool
    {
        return class_exists(self::PAYMENT_SERVICES)
            && method_exists(self::PAYMENT_SERVICES, 'initiatePayment')
            && method_exists(self::PAYMENT_SERVICES, 'paymentStatusQuery')
            && method_exists(self::PAYMENT_SERVICES, 'providerCapabilityQuery');
    }

    /**
     * Fail loud on resolution (pre-system wiring mistakes), never silently:
     * until the Payment module merges, confirmation cannot hand off to a
     * payment provider and the error must say so (parallel-wave safety).
     */
    private static function assertPaymentServicesRegistered(): void
    {
        if (! self::paymentModuleInstalled()) {
            throw new \RuntimeException(
                'The Payment module services (initiatePayment/paymentStatusQuery) are not registered; '
                . 'Checkout payment handoff requires the Payment module (wave-8 sibling, frozen seams '
                . 'already on disk). Merge modules/Payment before confirming checkout sessions.',
            );
        }
    }
}
