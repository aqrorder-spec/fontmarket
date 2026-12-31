<?php

declare(strict_types=1);

namespace Tests\Feature\Modules\Checkout;

use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Modules\Payment\Config\Services as PaymentServices;
use Tests\Support\TestCase;

/**
 * Provider RETURN landing over the REAL module DI (PAY-005 wave 4):
 * the Orders-v2 capture-on-return lane, proven with real HTTP responses
 * and persisted database state — the full chain (login -> staged
 * catalog/session rows -> POST confirm (fake route) -> GET
 * /checkout/{ref}/return -> CapturePendingPayment through the shared
 * fake adapter -> SettlePaymentSucceeded -> SQLite tables).
 *
 * Scenario matrix:
 *   1. happy path — the return landing captures the pending attempt
 *      server-side: attempt succeeded, verified transaction row, order
 *      paid, and the rendered page carries the FRESH post-capture
 *      payment state (the re-read after the capture);
 *   2. idempotence — a second return landing re-runs nothing (exactly
 *      one verified transaction, one attempt row);
 *   3. safety — an unresolvable attempt (no provider reference) never
 *      breaks the landing: the page still renders and no state moves.
 *
 * @covers PAY-005 CHK-004
 */
final class CheckoutReturnCaptureTest extends TestCase
{
    use FeatureTestTrait;
    use DatabaseTestTrait;

    /**
     * Shield tables (login) come from the once-migration; module tables
     * are ensured explicitly below (CheckoutConfirmPaymentRouteTest
     * pattern).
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

        $this->loginRouteBuyer();

        $this->setProvider('fake');
    }

    protected function tearDown(): void
    {
        $this->restoreProviderEnv();

        parent::tearDown();
    }

    // ----------------------------------------------------------------
    // (1) happy path — capture-on-return settles the payment
    // ----------------------------------------------------------------

    public function testTheReturnLandingCapturesThePendingAttemptAndSettlesIt(): void
    {
        $sessionRef = $this->stageUsdSession('CO-ReturnCap0000000001');

        $confirm = $this->postConfirm($sessionRef);
        $confirm->assertRedirect();

        $order = $this->singleOrderRow($sessionRef);
        $attemptId = $this->attemptIdForOrder((int) $order['id']);

        self::assertNotNull($attemptId, 'The fake route opened a payment attempt at confirm time.');

        $page = $this->getReturnLanding($sessionRef);

        $page->assertOK();
        // The re-read after the capture renders the FRESH payment state.
        $page->assertSee('succeeded');
        $page->assertSee('verified');

        // DB state: the capture went through the shared settlement
        // protocol — attempt succeeded + verified transaction + paid order.
        $attempt = $this->attemptRow($attemptId);
        self::assertSame('succeeded', $attempt['status']);

        $transaction = $this->verifiedTransactionForAttempt($attemptId);
        self::assertNotNull($transaction, 'The capture-on-return wrote the verified transaction row.');
        self::assertSame('fake', $transaction['provider']);
        self::assertSame('ftxn-' . $attempt['provider_reference'], $transaction['provider_txn_id']);

        self::assertSame('paid', $this->singleOrderRow($sessionRef)['status']);
    }

    // ----------------------------------------------------------------
    // (2) idempotence — a second landing re-runs nothing
    // ----------------------------------------------------------------

    public function testASecondReturnLandingReplaysNothing(): void
    {
        $sessionRef = $this->stageUsdSession('CO-ReturnTwice0000001');

        $this->postConfirm($sessionRef)->assertRedirect();
        $order = $this->singleOrderRow($sessionRef);
        $attemptId = $this->attemptIdForOrder((int) $order['id']);

        $first = $this->getReturnLanding($sessionRef);
        $first->assertOK();

        $second = $this->getReturnLanding($sessionRef);
        $second->assertOK();

        // Exactly ONE verified transaction for the whole double landing.
        self::assertSame(1, $this->verifiedTransactionCountForAttempt($attemptId));
        self::assertSame(1, (int) db()->table('payment_attempts')->where('order_id', (int) $order['id'])->countAllResults());
        self::assertSame('paid', $this->singleOrderRow($sessionRef)['status']);
    }

    // ----------------------------------------------------------------
    // (3) safety — an unresolvable attempt never breaks the landing
    // ----------------------------------------------------------------

    public function testAnAttemptWithoutAProviderReferenceNeverBreaksTheLanding(): void
    {
        $sessionRef = $this->stageUsdSession('CO-ReturnUnresolvable01');

        $this->postConfirm($sessionRef)->assertRedirect();

        $order = $this->singleOrderRow($sessionRef);
        $attemptId = $this->attemptIdForOrder((int) $order['id']);

        // Simulate a pre-column legacy row (no stored provider reference):
        // the capture closes unresolved — the landing must still render.
        db()->table('payment_attempts')->update(['provider_reference' => null], ['id' => $attemptId]);

        $page = $this->getReturnLanding($sessionRef);

        $page->assertOK();
        $page->assertSee('not confirmed yet');

        // No state moved: attempt stays initiated, order stays payable.
        self::assertSame('initiated', $this->attemptRow($attemptId)['status']);
        self::assertSame('pending_payment', $this->singleOrderRow($sessionRef)['status']);
        self::assertSame(0, $this->verifiedTransactionCountForAttempt($attemptId));
    }

    // ----------------------------------------------------------------
    // Fixtures (CheckoutConfirmPaymentRouteTest pattern, condensed)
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
        $suffix = bin2hex(random_bytes(4));

        helper('auth');

        $users = model(\CodeIgniter\Shield\Models\UserModel::class);

        $user = new \CodeIgniter\Shield\Entities\User();
        $user->fill([
            'username' => 'return-buyer-' . $suffix,
            'email'    => 'return-buyer-' . $suffix . '@example.test',
            'password' => 'SecretReturn1234!',
        ]);
        $users->save($user);

        $user = $users->findById($users->getInsertID());
        $user->addGroup('buyer');

        $this->buyerId = (int) $user->id;

        $this->loginShieldUser($user);
    }

    private function stageUsdSession(string $sessionRef): string
    {
        $suffix = bin2hex(random_bytes(4));

        db()->table('font_families')->insert([
            'family_name' => 'Return Family ' . $suffix,
            'foundry'     => 'Return Foundry',
            'created_at'  => '2026-12-24 10:00:00',
            'updated_at'  => '2026-12-24 10:00:00',
        ]);

        $familyId = (int) db()->insertID();

        db()->table('products')->insert([
            'creator_id'        => $this->buyerId,
            'font_family_id'    => $familyId,
            'slug'              => 'return-font-' . $suffix,
            'display_name'      => 'Return Font ' . $suffix,
            'status'            => 'published',
            'version'           => 1,
            'price_amount_minor' => 2500,
            'currency'          => 'USD',
            'created_at'        => '2026-12-24 10:00:00',
            'updated_at'        => '2026-12-24 10:00:00',
        ]);

        $productId = (int) db()->insertID();

        db()->table('license_templates')->insert([
            'id'        => 90002,
            'name'      => 'Return Desktop License',
            'slug'      => 'return-desktop-' . $suffix,
            'is_active' => 1,
        ]);

        db()->table('product_license_options')->insert([
            'product_id'          => $productId,
            'license_template_id' => 90002,
            'price_override'      => null,
            'is_default'          => 1,
            'is_active'           => 1,
            'created_at'         => '2026-12-24 10:00:00',
            'updated_at'         => '2026-12-24 10:00:00',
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
                        'product_slug'        => 'return-font-' . $suffix,
                        'product_display_name' => 'Return Font ' . $suffix,
                        'option_id'           => $optionId,
                        'template_id'         => 90002,
                        'template_name'       => 'Return Desktop License',
                        'quantity'            => 1,
                        'unit_price_minor'    => 2500,
                        'line_total_minor'    => 2500,
                        'currency'            => 'USD',
                        'inactive'            => false,
                    ],
                ],
                'subtotal_minor' => 2500,
                'currency'       => 'USD',
                'item_count'     => 1,
            ], JSON_THROW_ON_ERROR),
            'currency'       => 'USD',
            'subtotal_minor' => 2500,
            'total_minor'    => 2500,
            'status'         => 'initiated',
            'idempotency_key' => 'return-key-' . $suffix,
            // The window must be OPEN at run time — the checkout page's
            // expiry check evaluates WALL time (a hard-coded expiry is a time
            // bomb; this family detonated on 2026-12-31 12:00 UTC in the
            // sibling coupon lane — Lesson 47). Computed from the test clock.
            'expires_at'     => date('Y-m-d H:i:s', time() + 86400),
            'created_at'     => '2026-12-24 10:00:00',
            'updated_at'     => '2026-12-24 10:00:00',
        ]);

        return $sessionRef;
    }

    // ----------------------------------------------------------------
    // Provider env switching (+ the capture seam rebuild — the shared
    // command is built under the CURRENT provider, same discipline the
    // confirm lane applies to the initiatePayment seam)
    // ----------------------------------------------------------------

    private function setProvider(string $provider): void
    {
        // The module registrar is boot-once (pre_system); a standalone
        // phpunit invocation may not have booted it yet — the confirm
        // lane relies on suite ordering, this lane is self-sufficient.
        try {
            PaymentServices::initiatePayment(true);
        } catch (\RuntimeException $notRegistered) {
            // Central registrar: every module's services register once.
            \Config\Services::registerModules();
        }

        $this->providerEnvSnapshot = [
            'env'    => $_ENV['payment.provider'] ?? null,
            'server' => $_SERVER['payment.provider'] ?? null,
        ];

        $_ENV['payment.provider'] = $provider;
        unset($_SERVER['payment.provider']);

        // Rebuild BOTH the initiation and the capture seams under the new
        // provider id (the gateway adapter is selected at build time; the
        // memoized fake instance carries the sandbox sessions).
        try {
            PaymentServices::initiatePayment(true);
        } catch (\Modules\Payment\Domain\Exceptions\GatewayUnavailable $unregisteredProvider) {
            // Deliberate: same posture as the confirm lane's helper.
        }

        try {
            PaymentServices::capturePendingPayment(true);
        } catch (\Modules\Payment\Domain\Exceptions\GatewayUnavailable $unregisteredProvider) {
            // Deliberate: mirrored posture.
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

        PaymentServices::initiatePayment(true);
        PaymentServices::capturePendingPayment(true);

        $this->providerEnvSnapshot = [];
    }

    // ----------------------------------------------------------------
    // HTTP helpers
    // ----------------------------------------------------------------

    private function postConfirm(string $sessionRef): \CodeIgniter\Test\TestResponse
    {
        $params = [csrf_token() => csrf_hash()];

        return $this->post('checkout/sessions/' . $sessionRef . '/confirm', $params);
    }

    private function getReturnLanding(string $sessionRef): \CodeIgniter\Test\TestResponse
    {
        $this->withSession();

        return $this->get('checkout/' . $sessionRef . '/return');
    }

    // ----------------------------------------------------------------
    // DB assertions
    // ----------------------------------------------------------------

    /** @return array<string, mixed>|null */
    private function singleOrderRow(string $sessionRef): ?array
    {
        $row = db()->table('orders')
            ->join('checkout_sessions', 'checkout_sessions.order_id = orders.id', 'left')
            ->where('checkout_sessions.session_ref', $sessionRef)
            ->select('orders.*')
            ->get()
            ->getRowArray();

        self::assertNotNull($row, 'Exactly one order row is expected for ' . $sessionRef);

        return $row;
    }

    private function attemptIdForOrder(int $orderId): ?int
    {
        $row = db()->table('payment_attempts')
            ->select('id')
            ->where('order_id', $orderId)
            ->limit(1)
            ->get()
            ->getRowArray();

        return $row === null ? null : (int) $row['id'];
    }

    /** @return array<string, mixed>|null */
    private function attemptRow(int $attemptId): ?array
    {
        return db()->table('payment_attempts')->where('id', $attemptId)->get()->getRowArray();
    }

    /** @return array<string, mixed>|null */
    private function verifiedTransactionForAttempt(int $attemptId): ?array
    {
        return db()->table('payment_transactions')
            ->where('attempt_id', $attemptId)
            ->where('status', 'verified')
            ->get()
            ->getRowArray();
    }

    private function verifiedTransactionCountForAttempt(int $attemptId): int
    {
        return (int) db()->table('payment_transactions')
            ->where('attempt_id', $attemptId)
            ->where('status', 'verified')
            ->countAllResults();
    }
}
