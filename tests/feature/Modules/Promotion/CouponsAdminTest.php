<?php

declare(strict_types=1);

namespace Tests\Feature\Modules\Promotion;

use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\Table;
use Tests\Support\TestCase;

/**
 * Admin coupon surface over HTTP (PRD §6.10 MKT — the admin page list
 * includes Coupons): the area sits behind the session filter; the
 * permission floor is promotions.coupons.manage (admin only — buyer and
 * moderator are bounced); an admin creates/edits/deactivates coupons and
 * the usage ledger renders — every mutation is audit-recorded.
 *
 * @covers MKT-001 MKT-002
 */
final class CouponsAdminTest extends TestCase
{
    use FeatureTestTrait;
    use DatabaseTestTrait;

    protected $migrate     = false;
    protected $migrateOnce = false;
    protected $refresh     = false;
    protected $namespace   = null;

    protected function tearDown(): void
    {
        Table::truncateMaster();

        parent::tearDown();
    }

    public function testGuestIsRedirectedToLogin(): void
    {
        $result = $this->get('admin/promotions/coupons');

        $result->assertStatus(302);
        $result->assertRedirect();
        self::assertStringContainsString('login', (string) $result->getRedirectUrl());
    }

    public function testBuyerIsBouncedWithoutThePermission(): void
    {
        $this->loginAs('buyer');

        $result = $this->get('admin/promotions/coupons');

        $result->assertStatus(302);
        $result->assertRedirect();
        self::assertStringContainsString('/admin', (string) $result->getRedirectUrl());
    }

    public function testModeratorIsBouncedWithoutThePermission(): void
    {
        $this->loginAs('moderator');

        $result = $this->get('admin/promotions/coupons');

        $result->assertStatus(302);
        self::assertStringContainsString('/admin', (string) $result->getRedirectUrl());
    }

    public function testAdminSeesTheListAndCreateForm(): void
    {
        $this->loginAs('admin');

        $this->stageCoupon(['code' => 'SEEN']);

        $result = $this->get('admin/promotions/coupons');

        $result->assertStatus(200);
        $result->assertSee('Coupons', 'h1');
        $result->assertSee('SEEN');
        $result->assertSee('Create coupon', 'h2');
    }

    public function testAdminCreatesACoupon(): void
    {
        $this->loginAs('admin');

        $result = $this->post('admin/promotions/coupons', $this->withCsrf([
            'code'            => 'LAUNCH15',
            'discount_type'   => 'percentage',
            'discount_value'  => 15,
            'starts_at'       => '',
            'ends_at'         => '',
        ]));

        $result->assertStatus(302);
        $result->assertRedirect();

        $row = db()->table('coupons')->where('code', 'LAUNCH15')->get()->getRowArray();

        self::assertNotNull($row, 'The coupon must exist after the create round-trip.');
        self::assertSame('percentage', $row['discount_type']);
        self::assertSame('15', (string) $row['discount_value']);
        self::assertSame('1', (string) $row['is_active']);
        self::assertNull($row['usage_limit_global']);
        self::assertNull($row['starts_at']);

        // Every mutation is audit-recorded (MKT admin surface floor).
        $audit = db()->table('audit_logs')
            ->where('action', 'promotion.coupon_created')
            ->get()->getRowArray();

        self::assertNotNull($audit, 'coupon creation must be audit-recorded');
    }

    public function testInvalidShapeIsRefusedWithNoRow(): void
    {
        $this->loginAs('admin');

        $result = $this->post('admin/promotions/coupons', $this->withCsrf([
            'code'           => 'BADSHAPE',
            'discount_type'  => 'percentage',
            'discount_value' => 0, // outside 1..100
        ]));

        $result->assertStatus(302);

        self::assertSame(
            0,
            db()->table('coupons')->where('code', 'BADSHAPE')->countAllResults(),
            'An invalid shape must never persist a row.',
        );
    }

    public function testAdminEditsRulesAndTogglesActivation(): void
    {
        $this->loginAs('admin');

        $id = $this->stageCoupon(['code' => 'TOGGLE']);

        // Rules edit: 10% -> 25%.
        $result = $this->post("admin/promotions/coupons/{$id}", $this->withCsrf([
            'code'           => 'TOGGLE',
            'discount_type'  => 'percentage',
            'discount_value' => 25,
        ]));

        $result->assertStatus(302);

        self::assertSame('25', (string) db()->table('coupons')->where('id', $id)->get()->getRowArray()['discount_value']);

        // Deactivate -> the evaluation seam hides the coupon.
        $this->post("admin/promotions/coupons/{$id}/deactivate", $this->withCsrf([]));

        self::assertSame('0', (string) db()->table('coupons')->where('id', $id)->get()->getRowArray()['is_active']);

        $audit = db()->table('audit_logs')
            ->whereIn('action', ['promotion.coupon_updated', 'promotion.coupon_deactivated'])
            ->countAllResults();

        self::assertSame(2, $audit, 'rules edit + deactivation both audit-recorded');
    }

    public function testLedgerPageRendersRedemptionRows(): void
    {
        $this->loginAs('admin');

        $couponId = $this->stageCoupon(['code' => 'LEDGER']);
        $buyerId  = $this->stageUser();
        $orderId  = $this->stageOrder($buyerId);

        db()->table('coupon_redemptions')->insert([
            'coupon_id'       => $couponId,
            'order_id'        => $orderId,
            'buyer_id'       => $buyerId,
            'code_snapshot'  => 'LEDGER',
            'discount_minor' => 450,
            'coupon_snapshot' => '{"code":"LEDGER"}',
            'created_at'      => '2026-12-21 12:00:00',
        ]);

        $result = $this->get("admin/promotions/coupons/{$couponId}/redemptions");

        $result->assertStatus(200);
        $result->assertSee('LEDGER');
        $result->assertSee('#' . $orderId);
    }

    // ----------------------------------------------------------------
    // PM5-REM-02 (PM-AUD-05 PM5-PRO-04): paged lists, gate before form
    // parse, honest zeros
    // ----------------------------------------------------------------

    /**
     * PM5-PRO-04(c): both admin coupon lists page — a coupon past the
     * first page stays reachable (the single-page list silently hid
     * coupons beyond page one).
     */
    public function testCouponsPagePastTwentyAreReachable(): void
    {
        $this->loginAs('admin');

        // The target is staged FIRST (the OLDEST row — the list orders
        // id DESC): with the page parameter honored it is ONLY reachable
        // on page 2; a controller that ignores `page` shows page 1 twice
        // and the target is unreachable.
        $pageTwoId = $this->stageCoupon(['code' => 'PAGETWO']);

        for ($i = 1; $i <= 20; $i++) {
            $this->stageCoupon(['code' => 'FILLER' . str_pad((string) $i, 2, '0', STR_PAD_LEFT)]);
        }

        $result = $this->get('admin/promotions/coupons', ['page' => '2']);

        $result->assertStatus(200);
        $result->assertSee('PAGETWO', 'body');

        $row = db()->table('coupons')->where('id', $pageTwoId)->get()->getRowArray();
        self::assertNotNull($row, 'the staging row exists (page reachability is the assertion, not the row).');
    }

    public function testTheRedemptionsListPages(): void
    {
        $this->loginAs('admin');

        // A dummy coupon keeps the target coupon's id OFF the collision
        // course with the target order's id (the lane asserts on ids).
        $this->stageCoupon(['code' => 'DUMMY']);
        $couponId = $this->stageCoupon(['code' => 'PAGEDLEDGER']);
        $buyerId  = $this->stageUser();

        // 25 filler orders, then the target order LAST (its id is the
        // lane's discriminating marker — the dummy coupon keeps the ids
        // from colliding).
        $fillerOrderIds = [];

        for ($i = 1; $i <= 25; $i++) {
            $fillerOrderIds[] = $this->stageOrder($buyerId, $i);
        }

        $targetOrder = $this->stageOrder($buyerId, 26);

        // ...but the TARGET's redemption row is inserted FIRST (the OLDEST
        // row — the ledger orders id DESC): with the page parameter honored
        // it is ONLY reachable on page 2; 25 fillers (REDEMPTION_PAGE_SIZE)
        // keep it off page 1.
        db()->table('coupon_redemptions')->insert([
            'coupon_id'       => $couponId,
            'order_id'        => $targetOrder,
            'buyer_id'       => $buyerId,
            'code_snapshot'  => 'PAGEDLEDGER',
            'discount_minor' => 450,
            'coupon_snapshot' => '{"code":"PAGEDLEDGER"}',
            'created_at'      => '2026-12-21 12:00:00',
        ]);

        foreach ($fillerOrderIds as $fillerOrderId) {
            db()->table('coupon_redemptions')->insert([
                'coupon_id'       => $couponId,
                'order_id'        => $fillerOrderId,
                'buyer_id'       => $buyerId,
                'code_snapshot'  => 'PAGEDLEDGER',
                'discount_minor' => 450,
                'coupon_snapshot' => '{"code":"PAGEDLEDGER"}',
                'created_at'      => '2026-12-21 12:00:00',
            ]);
        }

        $result = $this->get("admin/promotions/coupons/{$couponId}/redemptions", ['page' => '2']);

        $result->assertStatus(200);
        $result->assertSee('#' . $targetOrder);
    }

    /**
     * PM5-PRO-04(d): a NON-ADMIN posting a garbage discount_type is
     * REFUSED (302/403) — never a \ValueError crash (500). Before the fix
     * readForm() parsed the form BEFORE the permission gate.
     */
    public function testAGarbageDiscountTypeFromANonAdminIsRefusedNotCrashed(): void
    {
        $this->loginAs('buyer');

        try {
            $result = $this->post('admin/promotions/coupons', $this->withCsrf([
                'code'           => 'GARBAGE',
                'discount_type'  => 'garbage',
                'discount_value' => 15,
            ]));

            $status = $result->response()->getStatusCode();

            self::assertContains(
                $status,
                [302, 403],
                sprintf('PM5-PRO-04(d): a non-admin is refused (302/403), never a crash — observed %d.', $status),
            );
        } catch (\ValueError $crash) {
            self::fail('PM5-PRO-04(d): a garbage discount_type from a non-admin must be REFUSED, never a \ValueError 500: ' . $crash->getMessage());
        }

        self::assertSame(0, db()->table('coupons')->where('code', 'GARBAGE')->countAllResults(), 'no row lands for the refused create.');
    }

    /**
     * PM5-PRO-04(e): `0` is an honest error, never "unlimited" — before
     * the fix nullablePostInt() erased 0 to null (an admin's typo silently
     * created an UNLIMITED coupon).
     */
    public function testAZeroUsageLimitIsAnErrorNotUnlimited(): void
    {
        $this->loginAs('admin');

        $result = $this->post('admin/promotions/coupons', $this->withCsrf([
            'code'              => 'ZEROFLAGS',
            'discount_type'     => 'percentage',
            'discount_value'    => 15,
            'usage_limit_global' => '0',
        ]));

        $result->assertStatus(302);

        self::assertSame(
            0,
            db()->table('coupons')->where('code', 'ZEROFLAGS')->countAllResults(),
            'PM5-PRO-04(e): a zero usage limit never persists a row — the entity floor refuses it as a form error.',
        );
    }

    // ----------------------------------------------------------------
    // Staging helpers
    // ----------------------------------------------------------------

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

    /**
     * @param array<string, mixed> $overrides
     */
    private function stageCoupon(array $overrides): int
    {
        db()->table('coupons')->insert(array_merge([
            'code'           => 'STAGE',
            'discount_type'  => 'percentage',
            'discount_value' => 10,
            'is_active'      => 1,
            'created_at'     => '2026-12-21 12:00:00',
            'updated_at'     => '2026-12-21 12:00:00',
        ], $overrides));

        return (int) db()->insertID();
    }

    private function stageUser(): int
    {
        helper('auth');

        $users = model(\CodeIgniter\Shield\Models\UserModel::class);

        $suffix = bin2hex(random_bytes(4));

        $user = new \CodeIgniter\Shield\Entities\User();
        $user->fill([
            'username' => 'coupon_buyer_' . $suffix,
            'email'    => 'coupon_buyer_' . $suffix . '@example.test',
            'password' => 'Secret1234!',
        ]);
        $users->save($user);

        return (int) $users->getInsertID();
    }

    private function stageOrder(int $buyerId, int $sequence = 1): int
    {
        db()->table('orders')->insert([
            'order_number'    => 'FM-CouponStage' . str_pad((string) $sequence, 4, '0', STR_PAD_LEFT),
            'buyer_id'        => $buyerId,
            'status'          => 'paid',
            'currency'        => 'USD',
            'subtotal_minor'  => 4500,
            'discount_minor'  => 450,
            'fee_minor'       => 0,
            'tax_minor'       => 0,
            'total_minor'     => 4050,
            'idempotency_key' => 'coupon-stage-key-' . $sequence,
            'placed_at'       => '2026-12-21 12:00:00',
            'paid_at'         => '2026-12-21 12:05:00',
            'created_at'      => '2026-12-21 12:00:00',
            'updated_at'      => '2026-12-21 12:05:00',
        ]);

        return (int) db()->insertID();
    }

    /**
     * @todo NEEDS_REVIEW (ADR-0014): Shield 1.2 public API — UserModel::save,
     *       User::addGroup, auth()->login (loginShieldUser seam).
     */
    private function loginAs(string $group): void
    {
        $suffix = bin2hex(random_bytes(4));

        helper('auth');

        $users = model(\CodeIgniter\Shield\Models\UserModel::class);

        $user = new \CodeIgniter\Shield\Entities\User();
        $user->fill([
            'username' => $group . '_' . $suffix,
            'email'    => $group . '_' . $suffix . '@example.test',
            'password' => 'Secret1234!',
        ]);
        $users->save($user);

        $user = $users->findById($users->getInsertID());
        $user->addGroup($group);

        $this->loginShieldUser($user);
    }
}
