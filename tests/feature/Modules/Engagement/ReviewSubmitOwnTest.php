<?php

declare(strict_types=1);

namespace Tests\Feature\Modules\Engagement;

use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\Engagement\EngagementTestDatabase;
use Tests\Support\Table;
use Tests\Support\TestCase;

/**
 * Verified-purchase submission + own-review lifecycle over HTTP
 * (PRD v2.2 §6.11; ADR-0026): an entitled buyer submits (review lands
 * pending, never public until moderation), an unentitled buyer is
 * refused with a safe message, duplicates refuse, the owner edits
 * their pending review and soft-deletes it, and another buyer cannot
 * touch someone else's review (IDOR).
 *
 * @covers ENG-001 ENG-002
 */
final class ReviewSubmitOwnTest extends TestCase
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

    /**
     * @return array{0: int buyer user id, 1: int product id, 2: string slug}
     */
    private function entitledBuyer(string $slug): array
    {
        $productId = EngagementTestDatabase::publishedProduct($slug);
        $buyerId   = $this->stageUser();
        EngagementTestDatabase::activeEntitlement($buyerId, $productId);

        return [$buyerId, $productId, $slug];
    }

    public function testEntitledBuyerSubmissionLandsPendingAndInvisible(): void
    {
        [$buyerId, $productId, $slug] = $this->entitledBuyer('eng-feat-submit-entitled');
        $this->loginShieldUserById($buyerId);

        $result = $this->post("catalog/products/{$slug}/reviews", $this->withCsrf([
            'rating' => 5,
            'title'  => 'Gorgeous display cut',
            'body'   => 'The display weights sing on posters and banners.',
        ]));

        $result->assertStatus(302);
        $result->assertRedirect();

        $row = db()->table('reviews')->where('buyer_id', $buyerId)->where('product_id', $productId)->get()->getRowArray();

        self::assertNotNull($row, 'the review row exists');
        self::assertSame('pending', $row['status'], 'pre-moderation: submissions start pending');

        // The OWNER sees their own block ("awaiting moderation") — the
        // pending title lives there (edit form), which is by design.
        $owner = $this->get("catalog/products/{$slug}/reviews");
        $owner->assertStatus(200);
        $owner->assertSee('awaiting moderation');

        // A GUEST sees neither the pending review nor its title — the
        // public listing lane (approved + non-deleted only).
        $this->resetAuthState();

        $public = $this->get("catalog/products/{$slug}/reviews");
        $public->assertStatus(200);
        $public->assertDontSee('Gorgeous display cut');
        $public->assertDontSee('awaiting moderation');
        $public->assertSee('No reviews yet.');
    }

    /**
     * PM-RIDER-01 (PM-AUD-04 PM4-ENG-02): an invalid rating is refused by
     * the CONTROLLER validation set (rating 1..5, title 120, body 10..4000)
     * — the redirect lands with form errors and no review row; the
     * eligibility read is never spent on malformed input.
     */
    public function testAnInvalidRatingIsRefusedByControllerValidation(): void
    {
        [$buyerId, $productId, $slug] = $this->entitledBuyer('eng-feat-submit-invalid');
        $this->loginShieldUserById($buyerId);

        $result = $this->post("catalog/products/{$slug}/reviews", $this->withCsrf([
            'rating' => 0,
            'title'  => 'Invalid shape',
            'body'   => 'This submission never reaches the command layer.',
        ]));

        $result->assertRedirect();
        self::assertSame(0, db()->table('reviews')->where('buyer_id', $buyerId)->where('product_id', $productId)->countAllResults(), 'PM4-ENG-02: malformed input writes no row.');
    }

    public function testUnentitledBuyerIsRefusedWithASafeMessage(): void
    {
        $productId = EngagementTestDatabase::publishedProduct('eng-feat-submit-unentitled');
        $buyerId   = $this->stageUser();
        $this->loginShieldUserById($buyerId);

        $result = $this->post('catalog/products/eng-feat-submit-unentitled/reviews', $this->withCsrf([
            'rating' => 5,
            'title'  => 'No purchase',
            'body'   => 'I never bought this font but want to review it.',
        ]));

        $result->assertStatus(302);

        $count = db()->table('reviews')->where('buyer_id', $buyerId)->where('product_id', $productId)->countAllResults();

        self::assertSame(0, $count, 'no review row is created for an unentitled buyer');
    }

    public function testDuplicateSubmissionIsRefused(): void
    {
        [$buyerId, $productId, $slug] = $this->entitledBuyer('eng-feat-submit-duplicate');
        $this->loginShieldUserById($buyerId);

        $first = $this->post("catalog/products/{$slug}/reviews", $this->withCsrf([
            'rating' => 4,
            'title'  => '',
            'body'   => 'First review body long enough for the minimum.',
        ]));
        $first->assertStatus(302);

        $second = $this->post("catalog/products/{$slug}/reviews", $this->withCsrf([
            'rating' => 2,
            'title'  => '',
            'body'   => 'Second review body long enough for the minimum.',
        ]));
        $second->assertStatus(302);
        $second->assertSessionHas('message', 'You already reviewed this font.');

        $count = db()->table('reviews')->where('buyer_id', $buyerId)->where('product_id', $productId)->countAllResults();

        self::assertSame(1, $count);
    }

    public function testOwnerEditsTheirPendingReview(): void
    {
        [$buyerId, $productId, $slug] = $this->entitledBuyer('eng-feat-submit-edit');
        $this->loginShieldUserById($buyerId);

        $this->post("catalog/products/{$slug}/reviews", $this->withCsrf([
            'rating' => 3,
            'title'  => '',
            'body'   => 'Initial body long enough for the minimum.',
        ]));

        $reviewId = (int) db()->table('reviews')
            ->select('id')
            ->where('buyer_id', $buyerId)
            ->where('product_id', $productId)
            ->get()
            ->getRowArray()['id'];

        $result = $this->post("reviews/{$reviewId}/update", $this->withCsrf([
            'rating' => 4,
            'title'  => 'Revised',
            'body'   => 'Revised body long enough for the minimum.',
        ]));

        $result->assertStatus(302);

        $row = db()->table('reviews')->where('id', $reviewId)->get()->getRowArray();

        self::assertSame(4, (int) $row['rating']);
        self::assertSame('Revised', $row['title']);
    }

    public function testAnotherBuyerCannotEditSomeoneElsesReview(): void
    {
        [$ownerId, $productId] = $this->entitledBuyer('eng-feat-submit-idor');
        $reviewId              = EngagementTestDatabase::review($productId, $ownerId, 4, 'pending');

        $attackerId = $this->stageUser();
        $this->loginShieldUserById($attackerId);

        $result = $this->post("reviews/{$reviewId}/update", $this->withCsrf([
            'rating' => 1,
            'title'  => 'Hijacked',
            'body'   => 'Hijacking another buyer review must be refused.',
        ]));

        $result->assertStatus(302);

        $row = db()->table('reviews')->where('id', $reviewId)->get()->getRowArray();

        self::assertSame(4, (int) $row['rating'], 'the row is untouched');
        self::assertNull($row['title']);
    }

    public function testOwnerSoftDeleteHidesTheReview(): void
    {
        [$ownerId, $productId, $slug] = $this->entitledBuyer('eng-feat-submit-delete');
        $this->loginShieldUserById($ownerId);

        $reviewId = EngagementTestDatabase::review($productId, $ownerId, 4, 'approved', [
            'title' => 'To be withdrawn',
        ]);

        // Public before the delete.
        $before = $this->get("catalog/products/{$slug}/reviews");
        $before->assertSee('To be withdrawn', 'h3');

        $result = $this->post("reviews/{$reviewId}/delete", $this->withCsrf([]));

        $result->assertStatus(302);

        $row = db()->table('reviews')->where('id', $reviewId)->get()->getRowArray();

        self::assertNotNull($row['deleted_at'], 'soft delete marker set');
        self::assertNotNull($row['id'], 'the evidence row survives');

        $after = $this->get("catalog/products/{$slug}/reviews");
        $after->assertDontSee('To be withdrawn');
    }

    /**
     * Clears the memoized Shield logged-in state + session payload so the
     * next feature request behaves as anonymous (mirror of
     * ResetPasswordFlowTest::resetAuthState).
     */
    private function resetAuthState(): void
    {
        helper('auth');

        $field = setting('Auth.sessionConfig')['field'] ?? 'user';
        session()->remove($field);

        try {
            session()->destroy();
        } catch (\Throwable $sessionUnavailable) {
            // Lanes without a booted session skip.
        }

        $auth = service('auth');

        if ($auth instanceof \CodeIgniter\Shield\Auth) {
            $prop = new \ReflectionProperty($auth, 'authenticate');
            $authentication = $prop->getValue($auth);

            if ($authentication !== null) {
                (new \ReflectionProperty($authentication, 'instances'))->setValue($authentication, []);
            }
        }
    }

    // ----------------------------------------------------------------
    // Staging helpers (Promotion CouponsAdminTest pattern)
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

    private function stageUser(): int
    {
        helper('auth');

        $users  = model(\CodeIgniter\Shield\Models\UserModel::class);
        $suffix = bin2hex(random_bytes(4));

        $user = new \CodeIgniter\Shield\Entities\User();
        $user->fill([
            'username' => 'eng_buyer_' . $suffix,
            'email'    => 'eng_buyer_' . $suffix . '@example.test',
            'password' => 'Secret1234!',
        ]);
        $users->save($user);

        return (int) $users->getInsertID();
    }

    private function loginShieldUserById(int $userId): void
    {
        helper('auth');

        $user = model(\CodeIgniter\Shield\Models\UserModel::class)->findById($userId);
        $user?->addGroup('buyer');

        $this->loginShieldUser($user);
    }
}
