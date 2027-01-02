<?php

declare(strict_types=1);

namespace Tests\Feature\Modules\Checkout;

use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Modules\Payment\Config\Services as PaymentServices;
use Tests\Support\TestCase;

/**
 * Checkout confirm HTTP surface over the REAL module DI (session-17
 * P0/P1, ADR-0025): the pre-order payment-route capability preflight
 * and the buyer-safe failure translation, proven with REAL HTTP
 * responses and PERSISTED DATABASE state — the full commerce chain
 * (login -> staged catalog/session rows -> POST confirm -> module use
 * cases -> SQLite tables), not fakes.
 *
 * Scenario matrix (the session-17 regression lanes):
 *   1. PayPal x USD  — preflight ACCEPTS (USD is on the REST list); the
 *      order is PLACED; the post-placement handoff then fails at the
 *      fail-closed credential gate (CI has no PayPal secrets) and the
 *      buyer sees the PaymentHandoffFailed message — order row EXISTS
 *      in pending_payment, and the durable initiation-intent row (F-01:
 *      initiated, provider_reference NULL — never a charge-capable row);
 *   2. PayPal x IDR  — preflight REFUSES BEFORE placement: no order row,
 *      no attempt row, session stays 'initiated', buyer sees the
 *      currency-specific PaymentRouteRefused message (DEC-IDR-PAYMENT-
 *      ROUTE stays OPEN; the refusal is the fail-closed half — never a
 *      conversion);
 *   3. fake x IDR   — the dev/test route accepts the marketplace set:
 *      order + payment attempt rows exist, session 'confirmed',
 *      redirect to the fake sandbox page;
 *   4. unknown provider — route refused pre-order (fail-closed, no
 *      adapter registered), no rows;
 *   5. double confirm on the fake route — idempotent: the second POST
 *      meets the already-processed refusal; still exactly ONE order;
 *   6. the crash window (PM5-REM-01, PM-AUD-05 PM5-PRO-02) — the
 *      placement committed, the session's confirmed move never did, and
 *      the live price moved since: the replay carries DIFFERENT money and
 *      is refused typed — the buyer is pointed at the orders page, still
 *      exactly ONE order (the original, at its original total), no
 *      second payment attempt.
 *
 * Buyer-safety (P1): every flash message asserted PRESENT is domain
 * vocabulary; provider ids, capability lists, and transport internals
 * are asserted ABSENT from the rendered page.
 *
 * @covers CHK-003 CHK-004 PAY-002
 */
final class CheckoutConfirmPaymentRouteTest extends TestCase
{
    use FeatureTestTrait;
    use DatabaseTestTrait;

    /**
     * Shield tables (login) come from the once-migration; module tables
     * are ensured explicitly below (module migration discovery is an
     * aggregator concern — Analytics lane pattern).
     *
     * @var bool
     */
    protected $migrate = true;

    /** @var bool */
    protected $migrateOnce = true;

    /** @var bool */
    protected $refresh = false;

    /** @var string|null */
    protected $namespace = null;

    private int $buyerId;

    /** Original payment.provider env snapshot (restored in tearDown). */
    private array $providerEnvSnapshot = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->ensureModuleTables();

        // The phpunit parent process never fires pre_system (PM5-REM-01):
        // the REAL module DI below needs the module services registered —
        // a targeted run otherwise leans on an earlier test having done it.
        \Config\Services::registerModules();

        $this->loginRouteBuyer();
    }

    protected function tearDown(): void
    {
        // Restore the provider env + the shared initiation seam BEFORE
        // the base per-test row isolation (rows are the base TestCase's
        // own job — never duplicated here).
        $this->restoreProviderEnv();

        parent::tearDown();
    }

    // ----------------------------------------------------------------
    // (1) PayPal x USD — preflight accepts; handoff fails fail-closed
    // ----------------------------------------------------------------

    public function testPayPalUsdPassesThePreflightAndPlacesTheOrderBeforeTheHandoffFails(): void
    {
        $this->setProvider('paypal');

        $sessionRef = $this->stageUsdSession('CO-PpUsdRoute000000001');

        $result = $this->postConfirm($sessionRef);

        $result->assertRedirect();
        self::assertStringContainsString(
            '/checkout/' . $sessionRef,
            (string) $result->getRedirectUrl(),
            'The buyer lands back on the session page (handoff failure is a retry, not a dead end).',
        );

        // The preflight ACCEPTED USD for PayPal — the ORDER EXISTS
        // (pending_payment, immutable USD amount; never charged).
        $order = $this->singleOrderRow($sessionRef);

        self::assertSame('pending_payment', $order['status']);
        self::assertSame('USD', $order['currency']);
        self::assertSame(2775, (int) $order['total_minor']); // +floor(2500×11%)=275

        // F-01 (financial P0 wave): the durable initiation-intent row
        // exists even though the adapter refused at the credential gate
        // (CI has no PayPal secrets — fail-closed, no silent fallback to
        // another provider): ONE row, status 'initiated', NO provider
        // session recorded (provider_reference NULL) — the visible
        // operational record, retryable under the same idempotency key.
        self::assertSame(1, $this->attemptCountForOrders([$order['id']]));

        $intentRow = db()->table('payment_attempts')
            ->where('order_id', $order['id'])
            ->limit(1)
            ->get()
            ->getRowArray();

        self::assertNotNull($intentRow);
        self::assertSame('initiated', $intentRow['status']);
        self::assertNull($intentRow['provider_reference'], 'A refused handoff records NO provider session — never a charge-capable row.');
        self::assertNull($intentRow['redirect_url']);

        // The session stays 'initiated' — the retry replays the SAME
        // order (idempotency key), never a second one.
        $sessionRow = $this->sessionRow($sessionRef);
        self::assertSame('initiated', $sessionRow['status']);
        self::assertNull($sessionRow['order_id']);

        // Buyer-safe flash: what a real browser sees on the follow-up.
        $page = $this->followUpSessionPage($sessionRef);

        $page->assertSee('Your order was placed, but the payment provider could not be reached to start payment.');
        $page->assertSee('You have not been charged.');
        $page->assertDontSee('paypal');
        $page->assertDontSee('clientSecret');
        $page->assertDontSee('clientId');
    }

    // ----------------------------------------------------------------
    // (2) PayPal x IDR — refused BEFORE the order exists
    // ----------------------------------------------------------------

    public function testPayPalIdrIsRefusedBeforeAnyOrderOrAttemptRowExists(): void
    {
        $this->setProvider('paypal');

        $sessionRef = $this->stageIdrSession('CO-PpIdrRoute000000001');

        $result = $this->postConfirm($sessionRef);

        $result->assertRedirect();
        self::assertStringContainsString('/checkout/' . $sessionRef, (string) $result->getRedirectUrl());

        // THE money assertion: NO order row and NO payment attempt row —
        // the old defect (orphaned pending_payment order + doomed
        // provider call + generic failure) is structurally impossible now.
        self::assertSame(0, $this->orderCountForSession($sessionRef), 'No order row may exist for a pre-order refusal.');
        self::assertSame(0, $this->attemptCountForOrders($this->allOrderIds()), 'No payment attempt row may exist.');

        $sessionRow = $this->sessionRow($sessionRef);
        self::assertSame('initiated', $sessionRow['status'], 'The session stays initiated.');
        self::assertNull($sessionRow['order_id']);
        self::assertNull($sessionRow['payment_attempt_ref']);

        // Buyer-safe flash: currency-specific, states no order was placed
        // and nothing was charged, directs to support — and NO provider
        // capability list, NO provider id, NO internals.
        $page = $this->followUpSessionPage($sessionRef);

        $page->assertSee('Payment in IDR is not available through the payment provider configured for this store.');
        $page->assertSee('No order was placed and you have not been charged.');
        $page->assertDontSee('paypal');
        $page->assertDontSee('AUD');
        $page->assertDontSee('BRL');
        $page->assertDontSee('provider supports');
    }

    // ----------------------------------------------------------------
    // (3) fake x IDR — dev/test route accepts the marketplace set
    // ----------------------------------------------------------------

    public function testTheFakeRouteConfirmsAnIdrOrderEndToEnd(): void
    {
        $this->setProvider('fake');

        $sessionRef = $this->stageIdrSession('CO-FakeIdrRoute000000001');

        $result = $this->postConfirm($sessionRef);

        $result->assertRedirect();
        self::assertStringContainsString(
            '/webhooks/fake/pay-sandbox',
            (string) $result->getRedirectUrl(),
            'The fake gateway hands the browser to its sandbox page (dev/test posture).',
        );

        $order = $this->singleOrderRow($sessionRef);

        self::assertSame('pending_payment', $order['status']);
        self::assertSame('IDR', $order['currency']);
        self::assertSame(2775, (int) $order['total_minor']); // +floor(2500×11%)=275

        // The payment attempt EXISTS on the fake route.
        self::assertSame(1, $this->attemptCountForOrders([$order['id']]));
        self::assertSame('fake', $this->attemptProviderForOrder((int) $order['id']));

        $sessionRow = $this->sessionRow($sessionRef);
        self::assertSame('confirmed', $sessionRow['status']);
        self::assertSame((int) $order['id'], (int) $sessionRow['order_id']);
        self::assertNotNull($sessionRow['payment_attempt_ref']);
    }

    // ----------------------------------------------------------------
    // (4) unknown provider — fail-closed, no order
    // ----------------------------------------------------------------

    public function testAnUnregisteredProviderIsRefusedBeforeAnyOrderExists(): void
    {
        $this->setProvider('not-a-registered-gateway');

        $sessionRef = $this->stageUsdSession('CO-UnknownRoute000000001');

        $result = $this->postConfirm($sessionRef);

        $result->assertRedirect();
        self::assertStringContainsString('/checkout/' . $sessionRef, (string) $result->getRedirectUrl());

        self::assertSame(0, $this->orderCountForSession($sessionRef));
        self::assertSame(0, $this->attemptCountForOrders($this->allOrderIds()));
        self::assertSame('initiated', $this->sessionRow($sessionRef)['status']);

        $page = $this->followUpSessionPage($sessionRef);

        $page->assertSee('The payment provider is not available for this store right now.');
        $page->assertSee('No order was placed and you have not been charged.');
        $page->assertDontSee('not-a-registered-gateway');
    }

    // ----------------------------------------------------------------
    // (5) double confirm — idempotent on the fake route
    // ----------------------------------------------------------------

    public function testADoubleConfirmIsIdempotent(): void
    {
        $this->setProvider('fake');

        $sessionRef = $this->stageUsdSession('CO-ReplayRoute0000000001');

        $first = $this->postConfirm($sessionRef);
        $first->assertRedirect();

        $order = $this->singleOrderRow($sessionRef);

        // Second POST on the now-confirmed session: the state machine
        // gate refuses; the landing page shows the placed order's state.
        $second = $this->postConfirm($sessionRef);
        $second->assertRedirect();
        self::assertStringContainsString('/checkout/' . $sessionRef, (string) $second->getRedirectUrl());

        // EXACTLY ONE order row, exactly one attempt — CHK-004.
        self::assertSame(1, $this->orderCountForSession($sessionRef));
        self::assertSame(1, $this->attemptCountForOrders([$order['id']]));

        $page = $this->followUpSessionPage($sessionRef);
        $page->assertSee('This checkout session was already processed.');
    }

    // ----------------------------------------------------------------
    // (6) the crash window — a replay carrying different money
    // ----------------------------------------------------------------

    public function testAReplayCarryingDifferentMoneyIsRefusedAndPointsAtTheExistingOrder(): void
    {
        $this->setProvider('fake');

        $sessionRef = $this->stageUsdSession('CO-ReplayMoney0000000001');

        $this->postConfirm($sessionRef)->assertRedirect();

        $order = $this->singleOrderRow($sessionRef);

        // The crash window: the placement committed, the session's
        // confirmed move never did — and the live price moved since.
        $snapshot  = json_decode((string) $this->sessionRow($sessionRef)['cart_snapshot'], true);
        $productId = (int) $snapshot['items'][0]['product_id'];

        db()->table('checkout_sessions')->where('session_ref', $sessionRef)->update(['status' => 'initiated']);
        db()->table('products')->where('id', $productId)->update(['price_amount_minor' => 3000]);

        $replay = $this->postConfirm($sessionRef);
        $replay->assertRedirect();
        self::assertStringContainsString('/account/orders', (string) $replay->getRedirectUrl(), 'The buyer is pointed at the order that exists, not back into a refusing session.');

        // Still EXACTLY the one original order at its original total, and
        // no second payment attempt — the refused replay placed nothing.
        self::assertSame(1, $this->orderCountForSession($sessionRef));
        self::assertSame(2775, (int) $this->singleOrderRow($sessionRef)['total_minor']);
        self::assertSame(1, $this->attemptCountForOrders([$order['id']]));
    }

    // ----------------------------------------------------------------
    // Fixtures: module tables, login, catalog + session staging
    // ----------------------------------------------------------------

    private function ensureModuleTables(): void
    {
        $migrations = [
            'license_templates'       => new \Modules\License\Database\Migrations\CreateLicenseTemplates(),
            'font_families'            => new \Modules\Catalog\Database\Migrations\CreateCatalogTables(),
            'product_license_options' => new \Modules\Catalog\Database\Migrations\CreateProductLicenseOptions(),
            'creator_stores'          => new \Modules\Creator\Database\Migrations\CreateCreatorTables(),
            'assets'                   => new \Modules\Asset\Database\Migrations\CreateAssetTables(),
            'orders'                   => new \Modules\Order\Database\Migrations\CreateOrderTables(),
            'outbox_events'            => new \Modules\Notification\Database\Migrations\CreateNotificationTables(),
            'audit_logs'               => new \Modules\Admin\Database\Migrations\CreateAuditLogs(),
            'payment_attempts'         => new \Modules\Payment\Database\Migrations\CreatePaymentTables(),
            'checkout_sessions'        => new \Modules\Checkout\Database\Migrations\CreateCheckoutSessions(),
        ];

        foreach ($migrations as $table => $migration) {
            if (! \Tests\Support\Table::exists($table)) {
                $migration->up();
            }
        }
    }

    private function loginRouteBuyer(): void
    {
        // FRESH user per test (Analytics lane pattern): the users table is
        // never truncated and Shield's real migration makes the test-added
        // `email` column unreachable as a lookup key (Shield stores email
        // in auth_identities), so a shared fixed username would collide
        // UNIQUE(username) on the second test — random suffix, one login,
        // no reuse.
        $suffix = bin2hex(random_bytes(4));

        helper('auth');

        $users = model(\CodeIgniter\Shield\Models\UserModel::class);

        $user = new \CodeIgniter\Shield\Entities\User();
        $user->fill([
            'username' => 'route-buyer-' . $suffix,
            'email'    => 'route-buyer-' . $suffix . '@example.test',
            'password' => 'SecretRoute1234!',
        ]);
        $users->save($user);

        $user = $users->findById($users->getInsertID());
        $user->addGroup('buyer');

        $this->buyerId = (int) $user->id;

        $this->loginShieldUser($user);
    }

    /**
     * Stage one published product + active option + the checkout session
     * row referencing it (the confirm revalidation reads CURRENT rows —
     * the snapshot prices are never trusted). The snapshot items carry
     * the FULL CartItemView::toArray shape the landing view renders
     * (product_display_name is REQUIRED by the view — no null guard).
     */
    private function stageSession(string $sessionRef, string $currency): string
    {
        $suffix = bin2hex(random_bytes(4));

        db()->table('font_families')->insert([
            'family_name' => 'Route Family ' . $suffix,
            'foundry'     => 'Route Foundry',
            'created_at'  => '2026-12-20 10:00:00',
            'updated_at'  => '2026-12-20 10:00:00',
        ]);

        $familyId = (int) db()->insertID();

        db()->table('products')->insert([
            'creator_id'        => $this->buyerId,
            'font_family_id'    => $familyId,
            'slug'              => 'route-font-' . $suffix,
            'display_name'      => 'Route Font ' . $suffix,
            'status'            => 'published',
            'version'           => 1,
            'price_amount_minor' => 2500,
            'currency'          => $currency,
            'created_at'        => '2026-12-20 10:00:00',
            'updated_at'        => '2026-12-20 10:00:00',
        ]);

        $productId = (int) db()->insertID();

        db()->table('license_templates')->insert([
            'id'        => 90001,
            'name'      => 'Route Desktop License',
            'slug'      => 'route-desktop-' . $suffix,
            'is_active' => 1,
        ]);

        db()->table('product_license_options')->insert([
            'product_id'          => $productId,
            'license_template_id' => 90001,
            'price_override'      => null,
            'is_default'          => 1,
            'is_active'           => 1,
            'created_at'          => '2026-12-20 10:00:00',
            'updated_at'          => '2026-12-20 10:00:00',
        ]);

        $optionId = (int) db()->insertID();

        db()->table('checkout_sessions')->insert([
            'session_ref'    => $sessionRef,
            'buyer_id'       => $this->buyerId,
            'cart_snapshot'  => (string) json_encode([
                'items' => [
                    [
                        'item_id'             => 1,
                        'product_id'          => $productId,
                        'product_slug'        => 'route-font-' . $suffix,
                        'product_display_name' => 'Route Font ' . $suffix,
                        'option_id'           => $optionId,
                        'template_id'         => 90001,
                        'template_name'       => 'Route Desktop License',
                        'quantity'            => 1,
                        'unit_price_minor'    => 2500,
                        'line_total_minor'    => 2500,
                        'currency'            => $currency,
                        'inactive'            => false,
                    ],
                ],
                'subtotal_minor' => 2500,
                'currency'       => $currency,
                'item_count'     => 1,
            ], JSON_THROW_ON_ERROR),
            'currency'       => $currency,
            'subtotal_minor' => 2500,
            'total_minor'    => 2500,
            'status'         => 'initiated',
            'idempotency_key' => 'route-key-' . $suffix,
            // The window must be OPEN at run time — the checkout page's
            // expiry check evaluates WALL time (a hard-coded expiry is a time
            // bomb; this family detonated on 2026-12-31 12:00 UTC in the
            // sibling coupon lane — Lesson 47). Computed from the test clock.
            'expires_at'     => date('Y-m-d H:i:s', time() + 86400),
            'created_at'     => '2026-12-20 10:00:00',
            'updated_at'     => '2026-12-20 10:00:00',
        ]);

        return $sessionRef;
    }

    private function stageUsdSession(string $sessionRef): string
    {
        return $this->stageSession($sessionRef, 'USD');
    }

    private function stageIdrSession(string $sessionRef): string
    {
        return $this->stageSession($sessionRef, 'IDR');
    }

    // ----------------------------------------------------------------
    // Provider env switching (PaymentRules reads env at runtime; the
    // cached shared initiatePayment seam is rebuilt fresh under the new
    // provider, and restored in tearDown — process state stays clean)
    // ----------------------------------------------------------------

    private function setProvider(string $provider): void
    {
        $this->providerEnvSnapshot = [
            'env'    => $_ENV['payment.provider'] ?? null,
            'server' => $_SERVER['payment.provider'] ?? null,
        ];

        $_ENV['payment.provider'] = $provider;
        unset($_SERVER['payment.provider']);

        // Rebuild the shared initiation seam under the new provider id
        // (the gateway adapter is selected at build time). An UNKNOWN
        // provider id refuses at resolution — the adapter registry's own
        // fail-closed posture — so the seam stays on the previous
        // REGISTERED provider; the PRE-ORDER preflight still reads the
        // env at call time and refuses the route BEFORE any order exists,
        // so the initiation seam is never reached for a refused route.
        try {
            PaymentServices::initiatePayment(true);
        } catch (\Modules\Payment\Domain\Exceptions\GatewayUnavailable $unregisteredProvider) {
            // Deliberate: the refusal under test happens at the preflight,
            // not at the seam rebuild.
        }
    }

    private function restoreProviderEnv(): void
    {
        if ($this->providerEnvSnapshot === []) {
            return;
        }

        if ($this->providerEnvSnapshot['env'] !== null) {
            $_ENV['payment.provider'] = $this->providerEnvSnapshot['env'];
        } else {
            unset($_ENV['payment.provider']);
        }

        if ($this->providerEnvSnapshot['server'] !== null) {
            $_SERVER['payment.provider'] = $this->providerEnvSnapshot['server'];
        } else {
            unset($_SERVER['payment.provider']);
        }

        // Re-resolve the shared seam under the restored provider so later
        // lanes in the same process see the original posture.
        PaymentServices::initiatePayment(true);

        $this->providerEnvSnapshot = [];
    }

    // ----------------------------------------------------------------
    // HTTP helpers
    // ----------------------------------------------------------------

    /**
     * POST the confirm action with the CSRF token pair (global csrf
     * filter + session filter — CheckoutAccessTest pattern).
     */
    private function postConfirm(string $sessionRef): \CodeIgniter\Test\TestResponse
    {
        $params = [csrf_token() => csrf_hash()];

        return $this->post('checkout/sessions/' . $sessionRef . '/confirm', $params);
    }

    /**
     * Follow-up GET of the session landing page carrying the post-request
     * $_SESSION snapshot (Shield login + the flash the redirect just
     * wrote) — withSession() with no argument restores that snapshot into
     * the next request (SettingsAccessTest pattern), so the page is
     * exactly what a real logged-in browser would render after the
     * redirect.
     */
    private function followUpSessionPage(string $sessionRef): \CodeIgniter\Test\TestResponse
    {
        $this->withSession();

        return $this->get('checkout/' . $sessionRef);
    }

    // ----------------------------------------------------------------
    // DB assertions (shared tests connection)
    // ----------------------------------------------------------------

    /** @return array<string, mixed>|null */
    private function sessionRow(string $sessionRef): ?array
    {
        return db()->table('checkout_sessions')
            ->where('session_ref', $sessionRef)
            ->limit(1)
            ->get()
            ->getRowArray();
    }

    private function orderCountForSession(string $sessionRef): int
    {
        $session = $this->sessionRow($sessionRef);

        if ($session === null || $session['idempotency_key'] === null) {
            return 0;
        }

        return (int) db()->table('orders')
            ->where('idempotency_key', $session['idempotency_key'])
            ->countAllResults();
    }

    /** @return array<string, mixed> */
    private function singleOrderRow(string $sessionRef): array
    {
        $session = $this->sessionRow($sessionRef);

        $row = db()->table('orders')
            ->where('idempotency_key', $session['idempotency_key'])
            ->limit(1)
            ->get()
            ->getRowArray();

        self::assertNotNull($row, 'Exactly one order row is expected for ' . $sessionRef);

        return $row;
    }

    /** @param list<int> $orderIds */
    private function attemptCountForOrders(array $orderIds): int
    {
        if ($orderIds === []) {
            return (int) db()->table('payment_attempts')->countAllResults();
        }

        return (int) db()->table('payment_attempts')
            ->whereIn('order_id', $orderIds)
            ->countAllResults();
    }

    private function attemptProviderForOrder(int $orderId): string
    {
        $row = db()->table('payment_attempts')
            ->select('provider')
            ->where('order_id', $orderId)
            ->limit(1)
            ->get()
            ->getRowArray();

        return (string) ($row['provider'] ?? '');
    }

    /** @return list<int> */
    private function allOrderIds(): array
    {
        return array_map(
            static fn (array $row): int => (int) $row['id'],
            db()->table('orders')->select('id')->get()->getResultArray(),
        );
    }
}
