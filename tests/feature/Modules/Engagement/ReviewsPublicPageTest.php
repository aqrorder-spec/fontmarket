<?php

declare(strict_types=1);

namespace Tests\Feature\Modules\Engagement;

use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\Engagement\EngagementTestDatabase;
use Tests\Support\Table;
use Tests\Support\TestCase;

/**
 * Public review page over HTTP (PRD v2.2 §6.11; ADR-0026): a guest
 * opens a published product's reviews and sees ONLY approved,
 * non-deleted reviews plus the computed rating summary — pending,
 * rejected, suspended and owner-deleted reviews never render, and
 * moderation internals (reasons) never surface on the public lane.
 *
 * @covers ENG-001
 */
final class ReviewsPublicPageTest extends TestCase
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

    public function testGuestSeesApprovedReviewsAndTheSummary(): void
    {
        $productId = EngagementTestDatabase::publishedProduct('eng-feat-reviews-public');
        EngagementTestDatabase::user(210);
        EngagementTestDatabase::user(211);

        EngagementTestDatabase::review($productId, 210, 5, 'approved', ['title' => 'Superb rhythm']);
        EngagementTestDatabase::review($productId, 211, 3, 'approved');

        $result = $this->get('catalog/products/eng-feat-reviews-public/reviews');

        $result->assertStatus(200);
        $result->assertSee('Superb rhythm', 'h3');
        $result->assertSee('Rating summary', 'h2');
        $result->assertSee('4.00');
        $result->assertSee('2 review');
    }

    public function testPendingRejectedSuspendedAndDeletedReviewsNeverRender(): void
    {
        $productId = EngagementTestDatabase::publishedProduct('eng-feat-reviews-hidden');
        EngagementTestDatabase::user(212);
        EngagementTestDatabase::user(213);
        EngagementTestDatabase::user(214);
        EngagementTestDatabase::user(215);

        // One buyer per review: UNIQUE(buyer_id, product_id) — one review
        // per buyer/product (ADR-0026 §4).
        EngagementTestDatabase::review($productId, 212, 5, 'pending', ['title' => 'Pending title']);
        EngagementTestDatabase::review($productId, 213, 4, 'rejected', ['title' => 'Rejected title']);
        EngagementTestDatabase::review($productId, 214, 2, 'suspended', ['title' => 'Suspended title']);
        EngagementTestDatabase::review($productId, 215, 1, 'approved', [
            'title'      => 'Deleted title',
            'deleted_at' => '2026-12-23 09:00:00',
        ]);

        $result = $this->get('catalog/products/eng-feat-reviews-hidden/reviews');

        $result->assertStatus(200);
        $result->assertSee('No reviews yet.');
        $result->assertDontSee('Pending title');
        $result->assertDontSee('Rejected title');
        $result->assertDontSee('Suspended title');
        $result->assertDontSee('Deleted title');
        $result->assertDontSee('moderation_reason');
    }

    public function testUnknownProductIsA404(): void
    {
        $result = $this->get('catalog/products/eng-feat-ghost-product/reviews');

        $result->assertStatus(404);
    }

    public function testGuestIsInvitedToSignInInsteadOfSeeingAForm(): void
    {
        $productId = EngagementTestDatabase::publishedProduct('eng-feat-reviews-guest');

        $result = $this->get('catalog/products/eng-feat-reviews-guest/reviews');

        $result->assertStatus(200);
        $result->assertSee('Sign in', 'a');
        $result->assertDontSee('Write a review', 'h2');
    }
}
