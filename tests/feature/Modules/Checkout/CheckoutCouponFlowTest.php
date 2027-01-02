<?php

declare(strict_types=1);

namespace Tests\Feature\Modules\Checkout;

use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Modules\Checkout\Infrastructure\Models\CheckoutSessionModel;
use Modules\Checkout\Infrastructure\Repositories\DatabaseCheckoutSessionRepository;
use Tests\Support\Checkout\CheckoutTestDatabase;
use Tests\Support\Table;
use Tests\Support\TestCase;

/**
 * Buyer coupon flow over HTTP (PRD §6.10 MKT through the checkout
 * session page): apply a valid code (session row carries the code + the
 * re-derived discount/total pair; the page shows the badge), a refused
 * code bounces back with the refusal reason and leaves the session
 * untouched, removal resets the discount, foreign sessions stay 404
 * (IDOR), and guests never pass the session filter.
 *
 * @covers MKT-001 MKT-002 CHK-002
 */
final class CheckoutCouponFlowTest extends TestCase
{
    use FeatureTestTrait;
    use DatabaseTestTrait;

    protected $migrate     = false;
    protected $migrateOnce = false;
    protected $refresh     = false;
    protected $namespace   = null;

    private const SESSION_REF = 'CO-CouponFlow000000001';

    private int $buyerId;

    private \CodeIgniter\Shield\Entities\User $buyerUser;

    protected function setUp(): void
    {
        parent::setUp();

        // A real Shield buyer (login requires the full Shield user shape —
        // the CheckoutTestDatabase bare-row stand-in cannot log in); the
        // login itself happens INSIDE each test (repo pattern: Shield
        // logins from setUp break the feature-lane request bootstrap).
        $this->createBuyer();

        // Coupon row: 10% off, no window/limits (open policy).
        db()->table('coupons')->insert([
            'code'           => 'SAVE10',
            'discount_type'  => 'percentage',
            'discount_value' => 10,
            'is_active'      => 1,
            'created_at'     => '2026-12-21 12:00:00',
            'updated_at'     => '2026-12-21 12:00:00',
        ]);

        // The buyer owns one initiated session with the two-line snapshot
        // (2500 + 2000 = 4500 subtotal; template ids 301/302 on the lines).
        // The window must be OPEN at run time — a hard-coded expiry is a time
        // bomb (this lane detonated on 2026-12-31 12:00 UTC when the seeded
        // window slipped into the past and can_confirm flipped to false, so
        // the coupon section — and its 'Remove coupon' control — stopped
        // rendering). Computed relative to the test's own clock.
        CheckoutTestDatabase::session($this->buyerId, self::SESSION_REF, [
            'expires_at'     => date('Y-m-d H:i:s', time() + 3600),
            'subtotal_minor' => 4500,
            'total_minor'    => 4500,
            'cart_snapshot'  => (string) json_encode([
                'items' => [
                    [
                        'product_id'          => 101,
                        'option_id'           => 21,
                        'template_id'         => 301,
                        'template_name'       => 'Desktop License',
                        'product_slug'        => 'first-font',
                        'product_display_name' => 'First Font',
                        'quantity'            => 1,
                        'unit_price_minor'    => 2500,
                        'line_total_minor'    => 2500,
                        'currency'            => 'USD',
                    ],
                    [
                        'product_id'          => 102,
                        'option_id'           => 22,
                        'template_id'         => 302,
                        'template_name'       => 'Webfont License',
                        'product_slug'        => 'second-font',
                        'product_display_name' => 'Second Font',
                        'quantity'            => 2,
                        'unit_price_minor'    => 1000,
                        'line_total_minor'    => 2000,
                        'currency'            => 'USD',
                    ],
                ],
                'subtotal_minor' => 4500,
                'currency'      => 'USD',
                'item_count'    => 2,
            ]),
        ]);
    }

    protected function tearDown(): void
    {
        Table::truncateMaster();

        parent::tearDown();
    }

    public function testGuestCannotApply(): void
    {
        $result = $this->post(
            'checkout/sessions/' . self::SESSION_REF . '/coupon',
            $this->withCsrf(['coupon_code' => 'SAVE10']),
        );

        $result->assertStatus(302);
        self::assertStringContainsString('login', (string) $result->getRedirectUrl());
    }

    public function testBuyerAppliesAValidCoupon(): void
    {
        $this->loginBuyer();

        $result = $this->post(
            'checkout/sessions/' . self::SESSION_REF . '/coupon',
            $this->withCsrf(['coupon_code' => 'save10']), // typed case never matters
        );

        $result->assertStatus(302);
        $result->assertRedirect();

        $row = $this->sessionRow();

        self::assertSame('SAVE10', $row['coupon_code']);
        self::assertSame('450', (string) $row['discount_minor'], '10% of 4500, integer floor');
        self::assertSame('4495', (string) $row['total_minor'], '4500 - 450 + floor(4050×11%)=445');

        // The landing page renders the badge + the discounted row.
        $page = $this->get('checkout/' . self::SESSION_REF);

        $page->assertStatus(200);
        $page->assertSee('SAVE10');
        $page->assertSee('Remove coupon');
    }

    public function testRefusedCodeLeavesTheSessionUntouched(): void
    {
        $this->loginBuyer();

        $result = $this->post(
            'checkout/sessions/' . self::SESSION_REF . '/coupon',
            $this->withCsrf(['coupon_code' => 'GHOST']),
        );

        $result->assertStatus(302);
        $result->assertRedirect();

        // PM5-REM-02 (PM-AUD-05 PM5-PRO-04a): the flash carries ONE
        // buyer-safe message — the machine reason never reaches the
        // buyer (it lands in the log lane instead).
        self::assertSame(
            'This coupon code is not valid.',
            $_SESSION['error'] ?? null,
            'The refusal is buyer-safe: one vocabulary, no machine reason.',
        );

        $row = $this->sessionRow();

        self::assertNull($row['coupon_code']);
        self::assertSame('0', (string) $row['discount_minor']);
        self::assertSame('4500', (string) $row['total_minor'], 'the staged pre-tax total stays untouched by the refusal.');
    }

    /**
     * PM5-REM-02 (PM-AUD-05 PM5-PRO-04a): the refusal the BUYER sees names
     * NO machine reason — one buyer-safe message for every refusal cause
     * (the reason is the enumeration oracle; it rides the LOG line only).
     */
    public function testARefusedCouponNamesNoReasonToTheBuyer(): void
    {
        $this->loginBuyer();

        $result = $this->post(
            'checkout/sessions/' . self::SESSION_REF . '/coupon',
            $this->withCsrf(['coupon_code' => 'GHOST']),
        );

        $result->assertStatus(302);
        $result->assertRedirect();

        self::assertSame(
            'This coupon code is not valid.',
            $_SESSION['error'] ?? null,
            'PM5-PRO-04(a): the flash never carries the machine reason (not_found/expired/...) — the buyer sees ONE buyer-safe message.',
        );

        $row = $this->sessionRow();

        self::assertNull($row['coupon_code']);
        self::assertSame('0', (string) $row['discount_minor']);
        self::assertSame('4500', (string) $row['total_minor'], 'the session stays untouched by the refusal (the STAGED pre-tax total).');
    }

    public function testBuyerRemovesTheAppliedCoupon(): void
    {
        $this->loginBuyer();

        $this->post(
            'checkout/sessions/' . self::SESSION_REF . '/coupon',
            $this->withCsrf(['coupon_code' => 'SAVE10']),
        );

        $result = $this->post(
            'checkout/sessions/' . self::SESSION_REF . '/coupon/remove',
            $this->withCsrf([]),
        );

        $result->assertStatus(302);

        $row = $this->sessionRow();

        self::assertNull($row['coupon_code']);
        self::assertSame('0', (string) $row['discount_minor']);
        self::assertSame('4995', (string) $row['total_minor']);
    }

    public function testForeignSessionIsAnIndistinguishable404(): void
    {
        $this->loginShieldUser($this->secondBuyer());

        $result = $this->post(
            'checkout/sessions/' . self::SESSION_REF . '/coupon',
            $this->withCsrf(['coupon_code' => 'SAVE10']),
        );

        $result->assertStatus(404);
    }

    // ----------------------------------------------------------------
    // Staging helpers
    // ----------------------------------------------------------------

    /**
     * @return array<string, mixed>|null
     */
    private function sessionRow(): ?array
    {
        return db()->table('checkout_sessions')
            ->where('session_ref', self::SESSION_REF)
            ->get()
            ->getRowArray();
    }

    /**
     * Create + log in the owning buyer (full Shield shape so the session
     * filter authenticates); the id becomes the session's buyer_id.
     *
     * @todo NEEDS_REVIEW (ADR-0014): Shield 1.2 public API — UserModel::save,
     *       User::addGroup, auth()->login (loginShieldUser seam).
     */
    private function createBuyer(): void
    {
        helper('auth');

        $users         = model(\CodeIgniter\Shield\Models\UserModel::class);
        $suffix        = bin2hex(random_bytes(4));

        $user = new \CodeIgniter\Shield\Entities\User();
        $user->fill([
            'username' => 'coupon_flow_' . $suffix,
            'email'    => 'coupon_flow_' . $suffix . '@example.test',
            'password' => 'Secret1234!',
        ]);
        $users->save($user);

        $this->buyerUser = $users->findById($users->getInsertID());
        $this->buyerUser->addGroup('buyer');
        $this->buyerId   = (int) $this->buyerUser->id;
    }

    private function loginBuyer(): void
    {
        $this->loginShieldUser($this->buyerUser);
    }

    private function secondBuyer(): \CodeIgniter\Shield\Entities\User
    {
        helper('auth');

        $users  = model(\CodeIgniter\Shield\Models\UserModel::class);
        $suffix = bin2hex(random_bytes(4));

        $user = new \CodeIgniter\Shield\Entities\User();
        $user->fill([
            'username' => 'coupon_other_' . $suffix,
            'email'    => 'coupon_other_' . $suffix . '@example.test',
            'password' => 'Secret1234!',
        ]);
        $users->save($user);

        $user = $users->findById($users->getInsertID());
        $user->addGroup('buyer');

        return $user;
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    private function withCsrf(array $params): array
    {
        $params[csrf_token()] = csrf_hash();

        return $params;
    }
}
