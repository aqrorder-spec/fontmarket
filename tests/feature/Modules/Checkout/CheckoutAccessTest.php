<?php

declare(strict_types=1);

namespace Tests\Feature\Modules\Checkout;

use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Modules\Checkout\Application\DTO\CheckoutSessionView;
use Modules\Checkout\Application\Queries\CheckoutSessionQuery;
use Modules\Checkout\Infrastructure\Models\CheckoutSessionModel;
use Modules\Checkout\Infrastructure\Repositories\DatabaseCheckoutSessionRepository;
use Tests\Support\Checkout\CheckoutTestDatabase;
use Tests\Support\Checkout\FakePaymentStatusQuery;
use Tests\Support\TestCase;

/**
 * Checkout surface access control (CHK-001..004; PRD §6.5): the
 * /checkout area requires a session (guest checkout is NOT implemented —
 * CHK-005 TBD, DEC-009 deviation: authenticated-only); a buyer never
 * sees another buyer's session — the buyer-scoped query returns null for
 * foreign session refs, which the controller renders as 404 (no data
 * leak, IDOR discipline).
 *
 * @covers CHK-001 CHK-002 CHK-003 CHK-004
 */
final class CheckoutAccessTest extends TestCase
{
    use FeatureTestTrait;
    use DatabaseTestTrait;

    /**
     * Tables are staged explicitly (CheckoutTestDatabase mirrors the
     * production migration order; checkout_sessions references users
     * only — the order_id logical reference carries no physical FK by
     * the fixed migration order).
     */
    protected $migrate     = false;
    protected $migrateOnce = false;
    protected $refresh     = false;
    protected $namespace   = null;

    private const BUYER_A = 7;
    private const BUYER_B = 9;

    private const SESSION_REF = 'CO-IdorCheckOne00000001';

    private CheckoutSessionQuery $sessionQuery;

    protected function setUp(): void
    {
        parent::setUp();

        CheckoutTestDatabase::stageAll([self::BUYER_A, self::BUYER_B]);

        $this->sessionQuery = new CheckoutSessionQuery(
            new DatabaseCheckoutSessionRepository(new CheckoutSessionModel()),
            static fn (int $orderId): ?\Modules\Payment\Application\DTO\PaymentStatusView
                => (new FakePaymentStatusQuery([
                    501 => FakePaymentStatusQuery::view(501, 'pending'),
                ]))->statusForOrder($orderId),
        );

        // Buyer A owns one initiated session (default fixture shape).
        CheckoutTestDatabase::session(self::BUYER_A, self::SESSION_REF, [
            'subtotal_minor' => 4500,
            'total_minor'    => 4500,
            'cart_snapshot'  => (string) json_encode([
                'items'         => [
                    ['product_id' => 101, 'option_id' => 21, 'quantity' => 1, 'unit_price_minor' => 2500, 'line_total_minor' => 2500, 'currency' => 'USD'],
                    ['product_id' => 102, 'option_id' => 22, 'quantity' => 2, 'unit_price_minor' => 1000, 'line_total_minor' => 2000, 'currency' => 'USD'],
                ],
                'subtotal_minor' => 4500,
                'currency'      => 'USD',
                'item_count'    => 2,
            ], JSON_THROW_ON_ERROR),
        ]);
    }

    protected function tearDown(): void
    {
        CheckoutTestDatabase::regressAll();

        parent::tearDown();
    }

    // ----------------------------------------------------------------
    // Session gate (AUTH-004: /checkout behind the session filter; guest
    // checkout NOT implemented — CHK-005 TBD / DEC-009 deviation)
    // ----------------------------------------------------------------

    public function testGuestIsRedirectedToLoginFromTheLandingPage(): void
    {
        $result = $this->get('checkout/' . self::SESSION_REF);

        $result->assertStatus(302);
        $result->assertRedirect();
        self::assertStringContainsString(
            'login',
            (string) $result->getRedirectUrl(),
            'The session filter pushes unauthenticated visitors to the login entry.',
        );
    }

    public function testGuestIsRedirectedToLoginFromTheReturnPage(): void
    {
        $result = $this->get('checkout/' . self::SESSION_REF . '/return');

        $result->assertStatus(302);
        $result->assertRedirect();
    }

    public function testGuestIsRedirectedToLoginFromInitiation(): void
    {
        // withCsrf: the global csrf filter runs before the route's session
        // filter; the guest POST must pass it to reach the login redirect.
        $result = $this->post('checkout/sessions', $this->withCsrf([]));

        $result->assertStatus(302);
        $result->assertRedirect();
        self::assertStringContainsString('login', (string) $result->getRedirectUrl());
    }

    public function testGuestIsRedirectedToLoginFromConfirmation(): void
    {
        $result = $this->post(
            'checkout/sessions/' . self::SESSION_REF . '/confirm',
            $this->withCsrf([]),
        );

        $result->assertStatus(302);
        $result->assertRedirect();
        self::assertStringContainsString('login', (string) $result->getRedirectUrl());
    }

    // ----------------------------------------------------------------
    // IDOR negatives (buyer B must never reach buyer A's session)
    // ----------------------------------------------------------------

    public function testForeignBuyerCannotResolveAnotherBuyersSession(): void
    {
        // The controller path for this lookup renders 404 when null.
        $view = $this->sessionQuery->findForBuyer(self::BUYER_B, self::SESSION_REF);

        self::assertNull($view, 'Buyer B must not resolve buyer A\'s session ref (404 at the controller).');
    }

    // ----------------------------------------------------------------
    // Owner positives
    // ----------------------------------------------------------------

    public function testOwnerResolvesTheirOwnSessionWithTheSnapshot(): void
    {
        $view = $this->sessionQuery->findForBuyer(self::BUYER_A, self::SESSION_REF);

        self::assertInstanceOf(CheckoutSessionView::class, $view);
        self::assertSame(self::SESSION_REF, $view->sessionRef);
        self::assertSame('initiated', $view->status);
        self::assertSame('USD', $view->currency);
        self::assertSame(4500, $view->totalMinor);
        self::assertCount(2, $view->items);
        self::assertNull($view->orderId, 'No order until confirm.');
        self::assertNull($view->paymentStatus, 'No payment status before an order exists (parallel-wave safe read).');
    }

    public function testOwnerResolvesThePaymentStatusOnceAnOrderExists(): void
    {
        CheckoutTestDatabase::session(self::BUYER_A, 'CO-ConfirmedSessionRef0001', [
            'status'              => 'confirmed',
            'order_id'            => 501,
            'payment_attempt_ref' => 'PAY-ATTEMPT-0001',
        ]);

        $view = $this->sessionQuery->findForBuyer(self::BUYER_A, 'CO-ConfirmedSessionRef0001');

        self::assertInstanceOf(CheckoutSessionView::class, $view);
        self::assertSame('confirmed', $view->status);
        self::assertSame(501, $view->orderId);
        self::assertSame('PAY-ATTEMPT-0001', $view->paymentAttemptRef);

        $payment = $view->paymentStatus;

        self::assertNotNull($payment, 'The payment status block resolves through the guarded seam once an order exists.');
        self::assertSame('pending', $payment['attempt_status']);
        self::assertSame('fake', $payment['provider']);
    }

    /**
     * Adds the CSRF token pair so the global csrf filter (everything except
     * `webhooks/*`) lets the guest POST reach the route's session filter.
     */
    private function withCsrf(array $params): array
    {
        $params[csrf_token()] = csrf_hash();

        return $params;
    }
}
