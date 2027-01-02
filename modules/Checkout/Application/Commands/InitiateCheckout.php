<?php

declare(strict_types=1);

namespace Modules\Checkout\Application\Commands;

use Common\Authorization\Authorizer;
use Common\Authorization\Permissions;
use Common\Contracts\OutboxInterface;
use Common\Identity\OpaqueId;
use Common\Money\Money;
use Common\Time\Clock;
use Common\Tx\AtomicTransaction;
use Modules\Cart\Application\Contracts\CartReadQueryInterface;
use Modules\Cart\Application\DTO\CartItemView;
use Modules\Checkout\Application\DTO\CheckoutSessionView;
use Modules\Checkout\Config\CheckoutRules;
use Modules\Checkout\Domain\Contracts\CheckoutSessionRepositoryInterface;
use Modules\Checkout\Domain\Entities\CheckoutSession;
use Modules\Checkout\Domain\Events\CheckoutStarted;
use Modules\Checkout\Domain\Exceptions\CartNotCheckable;
use Modules\Tax\Domain\TaxPolicy;
use Throwable;

/**
 * Checkout initiation use case (CHK-001/CHK-002; PRD §6.5): freeze the
 * buyer's cart into a checkout session.
 *
 * Steps:
 *   1. Permission gate: CHECKOUT_EXECUTE on the request-scoped actor
 *      (guest checkout is NOT implemented — CHK-005 TBD / DEC-009
 *      deviation: authenticated-only flows enforced by the session
 *      filter; this gate is the use-case floor beneath it).
 *   2. Read the cart through the frozen Cart module seam
 *      (CartReadQueryInterface::forUser — live server-resolved prices).
 *   3. Reject empty and wholly-inactive carts (CartNotCheckable). Stale
 *      lines the buyer left in the cart are excluded from the snapshot —
 *      only the ACTIVE, priced rows travel forward (CHK-001: the cart
 *      validates product/license activity server-side; a partially stale
 *      cart checks out with its live-priced remainder).
 *   4. SERVER-side totals: subtotal = sum(active line totals); fee/tax
 *      default 0 (TBD DEC-010/DEC-008); discount 0 (Promotion post-MVP);
 *      total = subtotal - discount + fee + tax. Nothing is ever read
 *      from a client-submitted price (CHK-002 — the browser only ever
 *      sent identifiers + quantity to the cart).
 *   5. Persist the session (opaque "CO-" ref, fresh OpaqueId idempotency
 *      key per initiation, cart_snapshot JSON, expires_at = now + TTL)
 *      and append the checkout.started outbox event INSIDE the same
 *      database transaction (invariant 15).
 *
 * The initiation snapshot is informational: confirm always RE-PRICES
 * live (CHK-002); the authoritative purchase snapshot lives on the order.
 *
 * @covers CHK-001 CHK-002
 */
final class InitiateCheckout
{
    public function __construct(
        private readonly CheckoutSessionRepositoryInterface $sessions,
        private readonly CartReadQueryInterface $cartReadQuery,
        private readonly Authorizer $authorizer,
        private readonly OutboxInterface $outbox,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @throws \Common\Authorization\AuthorizationDeniedException actor lacks CHECKOUT_EXECUTE
     * @throws CartNotCheckable                               cart empty or wholly inactive
     *
     * @throws \RuntimeException                             persistence failure
     */
    public function handle(int $userId): CheckoutSessionView
    {
        $this->authorizer->requirePermission(Permissions::CHECKOUT_EXECUTE);

        $cart = $this->cartReadQuery->forUser($userId);

        if ($cart->items === []) {
            throw CartNotCheckable::emptyCart();
        }

        $activeItems = array_values(array_filter(
            $cart->items,
            static fn (CartItemView $item): bool => ! $item->inactive,
        ));

        if ($activeItems === []) {
            throw CartNotCheckable::allInactive();
        }

        // (4) Server-side totals (CHK-002): integer minor units only
        // (ADR-0010); the resolved cart currency applies to every amount.
        $subtotal = 0;

        foreach ($activeItems as $item) {
            $subtotal += (int) ($item->lineTotalMinor ?? 0);
        }

        $currency = $cart->currency !== null ? (string) $cart->currency : '';

        if ($currency === '') {
            // Defensive: an active row always resolves a currency; an
            // empty one here means the cart seam degenerated — refuse
            // rather than persist an unpriceable session.
            throw CartNotCheckable::allInactive();
        }

        // Currency allowlist (owner decision 2026-12-22: IDR/USD): the
        // marketplace-supported set is enforced server-side before a
        // session can exist; a drifted/legacy cart row fails closed here
        // instead of opening a checkout in an unusable currency.
        if (! \Common\Money\SupportedCurrencies::isSupported($currency)) {
            throw \Modules\Checkout\Domain\Exceptions\UnsupportedCheckoutCurrency::forCurrency($currency);
        }

        $discount = CheckoutRules::DISCOUNT_MINOR_DEFAULT;
        $fee      = CheckoutRules::FEE_MINOR_DEFAULT;
        // D17-BUILD-01 (DEC-026, the owner-supplied rate): the tax share of
        // the POST-DISCOUNT paid base, computed through the Tax module's
        // pure policy — floor semantics, exact integer math (PRD §6.9).
        $tax      = TaxPolicy::taxMinorFor($subtotal - $discount);
        $total    = $subtotal - $discount + $fee + $tax;

        // Money floor (shared kernel): currency shape + non-negative minors.
        Money::fromMinor($subtotal, $currency);
        Money::fromMinor($total, $currency);

        // (5) Snapshot the validated cart view (ACTIVE rows only).
        $snapshot = [
            'items'         => array_map(
                static fn (CartItemView $item): array => $item->toArray(),
                $activeItems,
            ),
            'subtotal_minor' => $subtotal,
            'currency'      => $currency,
            'item_count'    => count($activeItems),
        ];

        $sessionRef     = CheckoutRules::SESSION_REF_PREFIX . OpaqueId::generate()->value;
        $idempotencyKey = OpaqueId::generate()->value;
        $expiresAt      = $this->clock->now()
            ->modify(sprintf('+%d seconds', CheckoutRules::SESSION_TTL_SECONDS))
            ->format('Y-m-d H:i:s');

        $snapshotJson = json_encode($snapshot, JSON_THROW_ON_ERROR);

        $session = CheckoutSession::initiate(
            $sessionRef,
            $userId,
            $snapshotJson,
            $currency,
            $subtotal,
            $discount,
            $fee,
            $tax,
            $total,
            $idempotencyKey,
            $expiresAt,
        );

        // Insert + outbox append in ONE transaction (invariant 15).
        // PM-RIDER-02 (PM3-CAT-08): inside the AtomicTransaction kernel —
        // a silently failed statement can never commit through the bare
        // primitive.
        $stored = AtomicTransaction::run(
            'checkout_sessions#' . $userId,
            function () use ($session, $userId, $total, $currency, $activeItems) {
                $stored = $this->sessions->insert($session);

                $this->outbox->append(new CheckoutStarted(
                    $stored->sessionRef,
                    $userId,
                    $total,
                    $currency,
                    count($activeItems),
                ));

                return $stored;
            },
        );

        return new CheckoutSessionView(
            sessionRef: $stored->sessionRef,
            status: $stored->statusValue(),
            currency: $currency,
            subtotalMinor: $subtotal,
            discountMinor: $discount,
            feeMinor: $fee,
            taxMinor: $tax,
            totalMinor: $total,
            itemCount: count($activeItems),
            orderId: null,
            paymentAttemptRef: null,
            couponCode: null,
            expiresAt: $stored->expiresAt,
            createdAt: $stored->createdAt,
            items: $snapshot['items'],
            paymentStatus: null,
        );
    }
}
