<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Checkout;

use Common\Authorization\AuthorizationDeniedException;
use Common\Authorization\Authorizer;
use Common\Authorization\Permissions;
use Modules\Checkout\Application\Commands\InitiateCheckout;
use Modules\Checkout\Domain\Entities\CheckoutSession;
use Modules\Checkout\Domain\Events\CheckoutStarted;
use Modules\Checkout\Domain\Exceptions\CartNotCheckable;
use Modules\Checkout\Domain\Exceptions\UnsupportedCheckoutCurrency;
use Tests\Support\Checkout\FixedClock;
use Tests\Support\Checkout\InMemoryCheckoutSessionRepository;
use Tests\Support\Checkout\SpyOutbox;
use Tests\Support\Checkout\StubCartReadQuery;
use Tests\Support\TestCase;

/**
 * Checkout initiation use case (CHK-001/CHK-002; PRD §6.5): the cart must
 * be non-empty and carry at least one ACTIVE line to start a session
 * (stale lines never travel into the snapshot); every total is computed
 * SERVER-side from the active line totals (the browser never sends a
 * price); each initiation mints a FRESH idempotency key and opaque
 * session ref (CHK-004 double-submit guard); the initiation emits
 * checkout.started through the outbox and stamps the TTL window.
 *
 * @covers LIC-002 CHK-001 CHK-002
 */
final class InitiateCheckoutTest extends TestCase
{
    private const BUYER = 7;

    private InMemoryCheckoutSessionRepository $sessions;

    private SpyOutbox $outbox;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sessions = new InMemoryCheckoutSessionRepository();
        $this->outbox   = new SpyOutbox();
    }

    // ----------------------------------------------------------------
    // CartNotCheckable gates (CHK-001)
    // ----------------------------------------------------------------

    public function testRejectsAnEmptyCart(): void
    {
        $this->expectException(CartNotCheckable::class);

        $this->command(StubCartReadQuery::cart(['empty' => true]))->handle(self::BUYER);
    }

    public function testRejectsAWhollyInactiveCart(): void
    {
        $this->expectException(CartNotCheckable::class);

        $this->command(StubCartReadQuery::cart([
            'firstInactive'  => true,
            'secondInactive' => true,
        ]))->handle(self::BUYER);
    }

    /**
     * Marketplace currency allowlist (owner decision 2026-12-22: IDR/USD):
     * a cart resolved in a currency outside the set — only reachable
     * through legacy/drifted pricing rows, since the pricing write path
     * enforces the same set — fails closed instead of opening a session.
     */
    public function testRejectsACartCurrencyOutsideTheMarketplaceSet(): void
    {
        $this->expectException(UnsupportedCheckoutCurrency::class);

        $this->command(StubCartReadQuery::cart(['currency' => 'EUR']))->handle(self::BUYER);
    }

    public function testPermissionGateFiresBeforeAnyCartRead(): void
    {
        // Actor holds orders read but NOT checkout.execute.
        $this->expectException(AuthorizationDeniedException::class);

        $this->command(StubCartReadQuery::cart(), [
            Permissions::ORDERS_SELF_READ,
        ])->handle(self::BUYER);
    }

    // ----------------------------------------------------------------
    // Partially stale carts check out with their LIVE-priced remainder
    // (CHK-001: the inactive line never enters the snapshot)
    // ----------------------------------------------------------------

    public function testExcludesInactiveLinesFromTheSnapshot(): void
    {
        $view = $this->command(StubCartReadQuery::cart(['secondInactive' => true]))->handle(self::BUYER);

        self::assertCount(1, $view->items);
        self::assertSame(101, (int) $view->items[0]['product_id']);
        self::assertSame(2500, $view->subtotalMinor);
        self::assertSame(2775, $view->totalMinor); // +floor(2500×11%)=275
        self::assertSame(1, $view->itemCount);
    }

    // ----------------------------------------------------------------
    // Server-side totals (CHK-002 — never a client sum)
    // ----------------------------------------------------------------

    public function testComputesTotalsFromTheActiveLineTotals(): void
    {
        // Cart: 2500 x1 + 1000 x2 -> subtotal 4500; fee=0 (DEC-010),
        // discount=0 — the tax is the OWNER-SUPPLIED 11% (D17-BUILD-01).
        $view = $this->command(StubCartReadQuery::cart())->handle(self::BUYER);

        self::assertSame(4500, $view->subtotalMinor);
        self::assertSame(0, $view->discountMinor);
        self::assertSame(0, $view->feeMinor);
        self::assertSame(495, $view->taxMinor);
        self::assertSame(4995, $view->totalMinor);
        self::assertSame('USD', $view->currency);
        self::assertSame('initiated', $view->status);
    }

    // ----------------------------------------------------------------
    // Idempotency + opaque reference (CHK-004)
    // ----------------------------------------------------------------

    public function testEachInitiationMintsAFreshIdempotencyKeyAndRef(): void
    {
        $first  = $this->command(StubCartReadQuery::cart())->handle(self::BUYER);
        $second = $this->command(StubCartReadQuery::cart())->handle(self::BUYER);

        self::assertNotSame($first->sessionRef, $second->sessionRef);
        self::assertMatchesRegularExpression('/^CO-[0-9A-Za-z]{22}$/', $first->sessionRef);

        $storedFirst  = $this->sessions->find(1);
        $storedSecond = $this->sessions->find(2);

        self::assertInstanceOf(CheckoutSession::class, $storedFirst);
        self::assertInstanceOf(CheckoutSession::class, $storedSecond);
        self::assertNotSame($storedFirst->idempotencyKey, $storedSecond->idempotencyKey);
        self::assertSame(2, count($this->sessions->rows));
    }

    // ----------------------------------------------------------------
    // Snapshot + TTL + event emission
    // ----------------------------------------------------------------

    public function testPersistsTheValidatedSnapshotAndTtlWindow(): void
    {
        $this->command(StubCartReadQuery::cart())->handle(self::BUYER);

        $stored = $this->sessions->find(1);

        self::assertInstanceOf(CheckoutSession::class, $stored);

        $snapshot = $stored->decodedSnapshot();

        self::assertSame(2, $snapshot['item_count']);
        self::assertSame(4500, $snapshot['subtotal_minor']);
        self::assertSame('USD', $snapshot['currency']);

        foreach ($snapshot['items'] as $item) {
            // Snapshot rows are CartItemView shapes — price fields are the
            // LIVE server-resolved values, never client input.
            self::assertArrayHasKey('unit_price_minor', $item);
            self::assertArrayHasKey('line_total_minor', $item);
            self::assertArrayHasKey('product_id', $item);
            self::assertArrayHasKey('option_id', $item);
        }

        // FixedClock 2026-12-18 12:00:00 + SESSION_TTL_SECONDS (86400).
        self::assertSame('2026-12-19 12:00:00', $stored->expiresAt);
    }

    public function testEmitsCheckoutStartedThroughTheOutbox(): void
    {
        $view = $this->command(StubCartReadQuery::cart())->handle(self::BUYER);

        self::assertCount(1, $this->outbox->events);
        self::assertInstanceOf(CheckoutStarted::class, $this->outbox->events[0]);

        $event = $this->outbox->events[0];

        self::assertSame('checkout.started', $event->eventName());
        self::assertSame($view->sessionRef, $event->aggregateId());
        self::assertSame(
            [
                'session_ref' => $view->sessionRef,
                'buyer_id'    => self::BUYER,
                'total_minor' => 4995,
                'currency'    => 'USD',
                'item_count'  => 2,
            ],
            $event->payload(),
        );
    }

    // ----------------------------------------------------------------
    // Fixture helpers
    // ----------------------------------------------------------------

    /**
     * @param list<string> $permissions
     */
    private function command(StubCartReadQuery $cart, array $permissions = [Permissions::CHECKOUT_EXECUTE]): InitiateCheckout
    {
        return new InitiateCheckout(
            $this->sessions,
            $cart,
            Authorizer::forActor($this->actorContext(self::BUYER, ['buyer'], $permissions)),
            $this->outbox,
            new FixedClock(),
        );
    }
}
