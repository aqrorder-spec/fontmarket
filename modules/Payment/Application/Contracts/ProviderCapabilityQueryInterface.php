<?php

declare(strict_types=1);

namespace Modules\Payment\Application\Contracts;

use Modules\Payment\Domain\Exceptions\GatewayUnavailable;
use Modules\Payment\Domain\Exceptions\UnsupportedCurrency;

/**
 * Payment-route capability seam (PAY-002 preflight; session-17 P0):
 * answers "does the CONFIGURED payment provider support this currency?"
 * BEFORE an order is placed, so an unsupported provider x currency route
 * (e.g. PayPal x IDR — PayPal's official REST currency list does not
 * include IDR) is refused at the checkout surface with NO orphaned
 * pending order and NO doomed provider call.
 *
 * Cross-module contract consumed by the Checkout module (the confirm
 * use case calls this seam between its state gate and order placement);
 * provider-specific capability rules stay INSIDE the Payment module —
 * Checkout never learns provider specifics and never hardcodes them.
 * This is a NEW additive seam: the frozen PaymentGatewayInterface /
 * InitiatePaymentInterface contracts are UNCHANGED (ADR-0025).
 *
 * Semantics:
 *   - pure capability inquiry — no provider network call, no state
 *     change, no credential requirement (capability sets are the
 *     adapters' own declared currency lists, not live probes);
 *   - the marketplace currency allowlist (SupportedCurrencies — owner
 *     decision 2026-12-22: IDR/USD) is re-asserted first (same floor as
 *     InitiatePayment step 2b), so a drifted/legacy currency is refused
 *     identically on both paths;
 *   - a provider id selected through config with no registered
 *     capability declaration fails LOUD (fail-closed), mirroring the
 *     adapter registry's GatewayUnavailable posture;
 *   - determinism: the same provider x currency inputs always yield the
 *     same verdict — safe to call repeatedly, idempotent by design.
 *
 * @throws UnsupportedCurrency currency outside the marketplace set or the provider capability set
 * @throws GatewayUnavailable  configured provider id has no registered adapter capability
 *
 * @covers PAY-002
 */
interface ProviderCapabilityQueryInterface
{
    /**
     * Assert the configured payment route (provider x currency) is
     * supported, before any order is placed or payment session opened.
     */
    public function assertRouteSupported(string $currency): void;
}
