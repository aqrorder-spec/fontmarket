<?php

declare(strict_types=1);

namespace Modules\Checkout\Application\Commands;

use Common\Authorization\Authorizer;
use Common\Authorization\Permissions;
use Common\Contracts\OutboxInterface;
use Common\Money\Money;
use Common\State\TransitionGuard;
use Common\Tx\AtomicTransaction;
use Modules\Catalog\Application\Contracts\ProductPricingQueryInterface;
use Modules\Checkout\Application\DTO\ConfirmCheckoutResult;
use Modules\Checkout\Config\CheckoutRules;
use Modules\Checkout\Domain\Contracts\CheckoutAssetVersionResolverInterface;
use Modules\Checkout\Domain\Contracts\CheckoutProductProjectionInterface;
use Modules\Checkout\Domain\Contracts\CheckoutSessionRepositoryInterface;
use Modules\Checkout\Domain\Entities\CheckoutSession;
use Modules\Checkout\Domain\Enums\CheckoutSessionStatus;
use Modules\Checkout\Domain\Events\CheckoutConfirmed;
use Modules\Checkout\Domain\Exceptions\CartNotCheckable;
use Modules\Checkout\Domain\Exceptions\CheckoutCurrencyMismatch;
use Modules\Checkout\Domain\Exceptions\CheckoutSessionNotFound;
use Modules\Checkout\Domain\Exceptions\CouponNoLongerValid;
use Modules\Checkout\Domain\Exceptions\PaymentHandoffFailed;
use Modules\Checkout\Domain\Exceptions\PaymentRouteRefused;
use Modules\License\Application\Contracts\LicenseOptionQueryInterface;
use Modules\Order\Application\Contracts\PlaceOrderInterface;
use Modules\Order\Application\DTO\OrderCreationResult;
use Modules\Order\Application\DTO\PlaceOrderItemRequest;
use Modules\Order\Application\DTO\PlaceOrderRequest;
use Modules\Payment\Application\Contracts\InitiatePaymentInterface;
use Modules\Payment\Application\Contracts\ProviderCapabilityQueryInterface;
use Modules\Payment\Application\DTO\InitiatePaymentRequest;
use Modules\Payment\Domain\Exceptions\GatewayUnavailable;
use Modules\Payment\Domain\Exceptions\UnsupportedCurrency;
use Modules\Promotion\Application\Contracts\CartPromotionInterface;
use Modules\Promotion\Application\Contracts\CouponRedemptionRecorderInterface;
use Modules\Promotion\Application\DTO\CouponEvaluation;
use Modules\Promotion\Domain\Exceptions\CouponExhausted;
use Modules\Promotion\Domain\Exceptions\InvalidCoupon;
use Modules\Tax\Domain\TaxPolicy;

/**
 * Checkout confirmation use case (CHK-003/CHK-004; PRD §6.5): place the
 * order and hand off to payment — the money-critical path of the module.
 *
 * Steps (frozen-seam discipline throughout):
 *   1. Permission gate: CHECKOUT_EXECUTE on the request-scoped actor.
 *   2. Load the session buyer-scoped (findByRefAndBuyer — IDOR guard: a
 *      foreign ref is indistinguishable from an unknown one,
 *      CheckoutSessionNotFound).
 *   3. State machine: TransitionGuard initiated -> confirmed (an already
 *      confirmed/terminal session throws InvalidTransitionException —
 *      CHK-004's session-side double-submit guard; the Order module's
 *      UNIQUE idempotency key is the second belt beneath it).
 *   4. LIVE revalidation and re-pricing (CHK-001/CHK-002): every snapshot
 *      line is re-resolved against the CURRENT catalog — option presence
 *      through the frozen ProductPricingQuery::findActiveOption seam,
 *      product row facts (published status, display name, base price,
 *      currency, creator identity) through the checkout product
 *      projection. Missing/inactive/unpriced lines are DROPPED and the
 *      totals are recomputed from the CURRENT live prices — the snapshot
 *      price is never trusted. A line whose live currency drifted from
 *      the session currency fails loud (CheckoutCurrencyMismatch) — the
 *      buyer restarts checkout rather than receiving a mixed-currency
 *      order.
 *   5. Per-line license terms snapshot through the frozen License seam
 *      (LicenseOptionQueryInterface::find) — {template_id,
 *      template_name, description, usage_limits}; LicenseTemplateSummary
 *      carries no template version, so none is recorded (TBD DEC-013).
 *   6. Per-line asset-version pin (CheckoutAssetVersionResolver over the
 *      frozen Asset repository seams): the product's current READY master
 *      version, null when none exists yet.
 *   7. Build the PlaceOrderRequest (buyerId = session buyer, idempotency
 *      key = the session's initiation key — a replayed confirm returns
 *      the ORIGINAL order, never a second one) and call the guarded
 *      Order placement seam.
 *   7a. PAYMENT-ROUTE CAPABILITY PREFLIGHT (session-17 P0, PAY-002,
 *      ADR-0025): BEFORE the order is placed, the configured provider's
 *      declared capability set is asserted against the session currency
 *      through the frozen ProviderCapabilityQueryInterface seam — an
 *      unsupported route (e.g. PayPal x IDR: PayPal's REST list excludes
 *      IDR, DEC-IDR-PAYMENT-ROUTE stays an OPEN owner decision) fails
 *      LOUD as PaymentRouteRefused with NO order row, NO payment attempt,
 *      NO doomed provider call (the old defect: the order lingered in
 *      pending_payment and the buyer got a generic failure). Checkout
 *      never hardcodes provider capability rules — they live inside the
 *      Payment module (ProviderCapabilityQuery); this seam is the
 *      pre-order twin of the provider-side check inside the adapters'
 *      createPayment, and no silent currency conversion ever happens.
 *   8. Call the guarded Payment initiation seam (InitiatePaymentRequest
 *      with the order's identity + live total; returnUrl/cancelUrl point
 *      at this module's session pages; the PAYMENT idempotency key is the
 *      SESSION's own initiation key — stable across confirm retries, so a
 *      retry after a step-10 persistence failure replays the SAME payment
 *      attempt instead of opening a second provider session for one order
 *      — audit PAY-001, wave 3). The Payment module cross-checks the
 *      amount against the order snapshot itself (PAY-001). A gateway
 *      failure at this post-placement handoff (outage/timeout/invalid
 *      provider response) is translated to PaymentHandoffFailed —
 *      buyer-safe message; the session stays 'initiated' so a retry
 *      replays the SAME order (idempotency key) and re-initiates payment
 *      (session-17 P1).
 *   9. Persist the session move (confirmed + order id + payment attempt
 *      reference) and append the checkout.confirmed outbox event INSIDE
 *      one three-valued-commit database transaction (invariant 15;
 *      AtomicTransaction — audit TXN-001, wave 3).
 *
 * MKT coupon lane (PRD §6.10, approved 2026-12-21): when the session
 * carries a coupon_code, step 4 re-evaluates the coupon LIVE through
 * the frozen Promotion seam (CHK-002 discipline — the apply-time verdict
 * is never trusted) and the computed discount enters the order snapshot
 * (PlaceOrderRequest couponSnapshot — PRD: every promo is stored in the
 * order snapshot). A refusal at confirm time (expired/exhausted/…)
 * fails LOUD (CouponNoLongerValidException) — the buyer removes the
 * coupon or restarts; the price never changes silently. The redemption
 * row itself is recorded through the idempotent recorder seam INSIDE
 * the step-9 transaction (one atomic move: session state + outbox +
 * usage ledger).
 *
 * Parallel-wave note: until the Payment module's registrar merges, step 8
 * throws the guarded provider's descriptive RuntimeException — the
 * session stays 'initiated' and the (idempotent) retry succeeds once the
 * sibling lands.
 *
 * @covers CHK-001 CHK-002 CHK-003 CHK-004 PAY-001 PAY-002
 */
final class ConfirmCheckout
{
    /** Only published products are purchasable (REA-MAP invariant 1). */
    private const STATUS_PUBLISHED = 'published';

    public function __construct(
        private readonly CheckoutSessionRepositoryInterface $sessions,
        private readonly ProductPricingQueryInterface $pricing,
        private readonly CheckoutProductProjectionInterface $products,
        private readonly LicenseOptionQueryInterface $licenseTemplates,
        private readonly CheckoutAssetVersionResolverInterface $assetVersions,
        private readonly PlaceOrderInterface $placeOrder,
        private readonly InitiatePaymentInterface $initiatePayment,
        private readonly ProviderCapabilityQueryInterface $routeCapability,
        private readonly Authorizer $authorizer,
        private readonly OutboxInterface $outbox,
        private readonly ?CartPromotionInterface $promotions = null,
        private readonly ?CouponRedemptionRecorderInterface $redemptionRecorder = null,
    ) {
    }

    /**
     * @throws \Common\Authorization\AuthorizationDeniedException actor lacks CHECKOUT_EXECUTE
     * @throws CheckoutSessionNotFound                          session unknown or foreign (IDOR)
     * @throws \Common\State\InvalidTransitionException          session not in 'initiated'
     * @throws CartNotCheckable                                 no purchasable line left after revalidation
     * @throws CheckoutCurrencyMismatch                         live line currency != session currency
     * @throws CouponNoLongerValid                              attached coupon refused at LIVE re-evaluation
     * @throws PaymentRouteRefused                               provider x currency route unsupported BEFORE order placement
     * @throws PaymentHandoffFailed                             order placed, gateway could not open the payment session
     * @throws OrderIdempotencyConflict                          the session's key already placed an order with different contents (PM5-PRO-02)
     * @throws \RuntimeException                                guarded seam unavailable / persistence failure
     */
    public function handle(int $userId, string $sessionRef): ConfirmCheckoutResult
    {
        // (1) Permission floor.
        $this->authorizer->requirePermission(Permissions::CHECKOUT_EXECUTE);

        // (2) Buyer-scoped load — the IDOR guard.
        $session = $this->sessions->findByRefAndBuyer($sessionRef, $userId);

        if ($session === null) {
            throw CheckoutSessionNotFound::forRef($sessionRef);
        }

        // (3) State machine gate.
        TransitionGuard::assert(
            $session->status(),
            CheckoutSessionStatus::CONFIRMED,
            CheckoutSessionStatus::MAP,
            'checkout.confirm',
        );

        // (4) LIVE revalidation + re-pricing over the initiation snapshot.
        $orderItems = $this->revalidatedItems($session);

        if ($orderItems === []) {
            throw CartNotCheckable::noPurchasableLines();
        }

        // Server-side totals from the CURRENT live prices (CHK-002).
        $subtotal = 0;

        foreach ($orderItems as $item) {
            $subtotal += $item->unitPriceMinor * $item->quantity;
        }

        // MKT-002: LIVE coupon re-evaluation (CHK-002 discipline). The
        // apply-time verdict is never trusted; a confirm-time refusal is
        // LOUD — the buyer removes the coupon or restarts checkout.
        $discount = CheckoutRules::DISCOUNT_MINOR_DEFAULT;
        $couponSnapshot = null;
        $couponEvaluation = null;

        if ($session->couponCode !== null && $this->promotions !== null) {
            $templateIds = [];

            foreach ($orderItems as $item) {
                $templateId = (int) ($item->licenseSnapshot['template_id'] ?? 0);

                if ($templateId > 0 && ! in_array($templateId, $templateIds, true)) {
                    $templateIds[] = $templateId;
                }
            }

            try {
                $couponEvaluation = $this->promotions->evaluate(
                    $session->couponCode,
                    $userId,
                    $subtotal,
                    $templateIds,
                );
            } catch (InvalidCoupon $refused) {
                throw CouponNoLongerValid::fromRefusal($refused);
            }

            $discount        = $couponEvaluation->discountMinor;
            $couponSnapshot  = $couponEvaluation->snapshot;

            // F-03 (financial P0 wave): the funding policy must be
            // EXPLICIT on the immutable snapshot the order row will
            // carry — 'platform' (ADR-0019, the only supported policy;
            // CheckoutRules::COUPON_FUNDING_SOURCE is the configured
            // boundary). A snapshot carrying any other/unknown funding
            // source is REFUSED here — never settled later under a
            // silently-wrong policy.
            $fundingSource = (string) ($couponSnapshot['funding_source'] ?? '');

            if ($fundingSource !== CheckoutRules::COUPON_FUNDING_SOURCE) {
                log_message(
                    'error',
                    '[checkout] coupon "{code}" carries unsupported funding source "{funding}"; confirm refused.',
                    ['code' => $session->couponCode, 'funding' => $fundingSource !== '' ? $fundingSource : '(absent)'],
                );

                throw CouponNoLongerValid::forFundingSource($session->couponCode, $fundingSource);
            }
        }

        $fee      = CheckoutRules::FEE_MINOR_DEFAULT;
        // D17-BUILD-01 (TAX-001): the tax computed at CONFIRM time is the
        // value that LOCKS into the order's tax_minor — the order's own
        // column IS the locked tax snapshot (the owner-supplied 11% rate,
        // post-discount base, floor).
        $tax      = TaxPolicy::taxMinorFor($subtotal - $discount);
        $total    = $subtotal - $discount + $fee + $tax;

        // Money floor (shared kernel): currency shape + non-negative minors.
        Money::fromMinor($subtotal, $session->currency);
        Money::fromMinor($total, $session->currency);

        // (7a) PAYMENT-ROUTE CAPABILITY PREFLIGHT (session-17 P0, ADR-0025):
        // refuse an unsupported provider x currency route BEFORE the order
        // row exists — no orphaned pending_payment order, no doomed provider
        // call (e.g. PayPal x IDR). The verdict is a PURE capability lookup
        // inside the Payment module (no transport, no credentials); the
        // refusal is the fail-closed half of DEC-IDR-PAYMENT-ROUTE — a
        // silent IDR->USD conversion NEVER happens here.
        try {
            $this->routeCapability->assertRouteSupported($session->currency);
        } catch (UnsupportedCurrency $refused) {
            log_message('error', '[checkout] payment route refused for {ref} ({currency}): {msg}', [
                'ref'      => $sessionRef,
                'currency' => $session->currency,
                'msg'      => $refused->getMessage(),
            ]);

            throw PaymentRouteRefused::forUnsupportedCurrency($session->currency);
        } catch (GatewayUnavailable $refused) {
            log_message('error', '[checkout] payment route refused for {ref}: {msg}', [
                'ref' => $sessionRef,
                'msg' => $refused->getMessage(),
            ]);

            throw PaymentRouteRefused::forUnavailableProvider();
        }

        // (7/8) Guarded placement + the coupon claim — ONE boundary
        // (PM5-REM-01, PM-AUD-05 PM5-PRO-02). Idempotency key = the session's
        // initiation key: a replayed confirm returns the ORIGINAL order
        // (PlaceOrder refuses a replay that carries different money). The
        // claim used to run in step 10 — AFTER placement and the provider
        // session — so a refused slot left a committed pending_payment order
        // carrying the discount with no ledger row, and the retry booked it.
        // Here the order row and its redemption row are one fact: a refused
        // slot rolls the placement back and nothing reaches the provider.
        // UNIQUE(order_id) + the recorder's idempotent arm keep a step-10
        // retry single-counted.
        $creation = AtomicTransaction::run(
            'checkout_place#' . $sessionRef,
            function () use ($session, $userId, $subtotal, $discount, $fee, $tax, $total, $orderItems, $couponSnapshot, $couponEvaluation): OrderCreationResult {
                $creation = $this->placeOrder->place(new PlaceOrderRequest(
                    $userId,
                    $session->idempotencyKey,
                    $session->currency,
                    $subtotal,
                    $discount,
                    $fee,
                    $tax,
                    $total,
                    $orderItems,
                    $couponSnapshot,
                ));

                if ($couponEvaluation !== null && $this->redemptionRecorder !== null) {
                    try {
                        $this->redemptionRecorder->record($couponEvaluation, (int) $creation->orderId, $userId);
                    } catch (CouponExhausted $exhausted) {
                        // MKT-001 (wave 3): the claim re-verified the limits
                        // INSIDE the placement boundary and a concurrent
                        // confirm took the last slot — the order rolls back
                        // with it and the buyer gets the SAME loud
                        // confirm-time refusal (never a silent price change,
                        // never an orphan pending_payment order).
                        throw CouponNoLongerValid::fromClaimExhaustion($exhausted);
                    }
                }

                return $creation;
            },
        );

        // (9) Guarded payment initiation — the PAYMENT idempotency key is
        // the SESSION's initiation key (PAY-001, wave 3): one session =
        // one order = one payment attempt. A confirm retry after a
        // step-10 persistence failure replays the placement (same order)
        // and the SAME payment attempt through the stable key — never a
        // second provider session for one order; the browser lands back
        // on this session's pages (browser redirects are NOT proof of
        // payment — PRD §6.6; the landing page reads the payment-side
        // status through the seam). A gateway failure here (outage/
        // timeout/invalid response — the Payment module surfaces ALL of
        // them as GatewayUnavailable) translates to the buyer-safe
        // PaymentHandoffFailed; the session STAYS 'initiated', so a
        // retry replays the same order (placement idempotency) and the
        // same payment attempt — never a second order, never a second
        // provider session.
        try {
            $instruction = $this->initiatePayment->initiate(new InitiatePaymentRequest(
                $creation->orderId,
                $creation->orderNumber,
                $userId,
                $total,
                $session->currency,
                '/checkout/' . $sessionRef . '/return',
                '/checkout/' . $sessionRef,
                $session->idempotencyKey,
            ));
        } catch (GatewayUnavailable $failure) {
            log_message('error', '[checkout] payment handoff failed for order {order} ({ref}): {reason}', [
                'order'  => $creation->orderNumber,
                'ref'    => $sessionRef,
                'reason' => $failure->getMessage(),
            ]);

            throw PaymentHandoffFailed::fromGatewayFailure($failure);
        }

        // (10) Atomic persist + event (invariant 15) — the session's
        // conditional move and CheckoutConfirmed share one boundary (the
        // coupon claim moved into the placement boundary in step 7/8).
        AtomicTransaction::run(
            'checkout_sessions#' . (int) $session->id,
            function () use ($session, $creation, $instruction, $sessionRef, $total): void {
                // CHK-001 (wave 3): the conditional transition — a session
                // raced past 'initiated' by a concurrent writer moves
                // NOTHING and surfaces the typed transition failure.
                $moved = $this->sessions->updateStatus(
                    (int) $session->id,
                    CheckoutSessionStatus::INITIATED,
                    CheckoutSessionStatus::CONFIRMED,
                    $creation->orderId,
                    $instruction->attemptReference,
                );

                if (! $moved) {
                    throw new \Common\State\InvalidTransitionException(
                        CheckoutSessionStatus::INITIATED->value,
                        CheckoutSessionStatus::CONFIRMED->value,
                        'checkout_sessions#' . (string) $session->id,
                        'the session raced past the expected state (conditional update moved 0 rows)',
                    );
                }

                $this->outbox->append(new CheckoutConfirmed(
                    $sessionRef,
                    $creation->orderId,
                    $total,
                    $session->currency,
                ));
            },
        );

        return new ConfirmCheckoutResult(
            orderNumber: $creation->orderNumber,
            orderId: $creation->orderId,
            paymentRedirectUrl: $instruction->redirectUrl,
            status: CheckoutSessionStatus::CONFIRMED->value,
            orderStatus: $creation->status,
            replayed: $creation->replayed,
        );
    }

    /**
     * (4)+(5)+(6) Live revalidation: one product-identity read for the
     * whole batch, one pricing-seam read per line, license terms and the
     * asset-version pin per surviving line. Dropped lines never reach the
     * order (CHK-001: server re-prices, never trusts the snapshot).
     *
     * @param CheckoutSession $session the initiation snapshot source
     *
     * @return list<PlaceOrderItemRequest> the re-priced order lines
     */
    private function revalidatedItems(CheckoutSession $session): array
    {
        $snapshot = $session->decodedSnapshot();
        $rows     = is_array($snapshot['items'] ?? null) ? $snapshot['items'] : [];

        $productIds = array_values(array_unique(array_map(
            static fn (array $row): int => (int) ($row['product_id'] ?? 0),
            $rows,
        )));

        $identity = $productIds === [] ? [] : $this->products->identityMap($productIds);

        $orderItems = [];

        foreach ($rows as $row) {
            $productId = (int) ($row['product_id'] ?? 0);
            $optionId  = (int) ($row['option_id'] ?? 0);
            $quantity  = max(1, (int) ($row['quantity'] ?? 1));

            $product = $identity[$productId] ?? null;

            // Product gone from the projection: drop the line, reprice.
            if ($product === null) {
                continue;
            }

            // Unpublished since initiation: drop the line, reprice.
            if (($product['status'] ?? '') !== self::STATUS_PUBLISHED) {
                continue;
            }

            // Option absent/inactive/scoped elsewhere: drop, reprice.
            $option = $this->pricing->findActiveOption($productId, $optionId);

            if ($option === null) {
                continue;
            }

            // CURRENT live unit price: the option override when set, the
            // product base price otherwise — never the snapshot price.
            $unitPrice = $option->priceOverrideMinor
                ?? ($product['price_amount_minor'] ?? null);

            if ($unitPrice === null) {
                continue;
            }

            $lineCurrency = (string) ($option->productCurrency
                ?? $product['currency']
                ?? $session->currency);

            if ($lineCurrency !== $session->currency) {
                throw CheckoutCurrencyMismatch::between($session->currency, $lineCurrency);
            }

            $orderItems[] = new PlaceOrderItemRequest(
                productId: $productId,
                productSlug: (string) ($product['slug'] ?? $row['product_slug'] ?? ''),
                productDisplayName: (string) ($product['display_name'] ?? $row['product_display_name'] ?? ''),
                creatorId: (int) ($product['creator_id'] ?? 0),
                creatorDisplayName: (string) ($product['creator_display_name'] ?? ''),
                licenseOptionId: $optionId,
                licenseSnapshot: $this->licenseSnapshotFor($option->licenseTemplateId, $option->templateName),
                assetVersionId: $this->assetVersions->resolveMasterVersionId($productId),
                unitPriceMinor: (int) $unitPrice,
                discountMinor: CheckoutRules::DISCOUNT_MINOR_DEFAULT,
                feeMinor: CheckoutRules::FEE_MINOR_DEFAULT,
                totalMinor: ((int) $unitPrice - CheckoutRules::DISCOUNT_MINOR_DEFAULT
                    + CheckoutRules::FEE_MINOR_DEFAULT) * $quantity,
                quantity: $quantity,
            );
        }

        return $orderItems;
    }

    /**
     * (5) Immutable license terms snapshot through the frozen License
     * seam. A missing template falls back to the option-carried name with
     * empty terms — a purchasable option is never blocked by template
     * lookup drift (the Catalog module itself resolves names the same
     * way). No template_version key: LicenseTemplateSummary carries no
     * version (TBD DEC-013).
     *
     * @return array<string, mixed>
     */
    private function licenseSnapshotFor(int $templateId, ?string $fallbackName): array
    {
        $template = $this->licenseTemplates->find($templateId);

        $usageLimits = [];

        foreach ($template?->usageLimits ?? [] as $limit) {
            $usageLimits[] = $limit->toArray();
        }

        return [
            'template_id'   => $templateId,
            'template_name' => $template?->name ?? (string) ($fallbackName ?? ''),
            'description'   => $template?->description ?? '',
            'usage_limits'  => $usageLimits,
        ];
    }
}
