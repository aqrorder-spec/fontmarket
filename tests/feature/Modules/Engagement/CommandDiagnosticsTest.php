<?php

declare(strict_types=1);

namespace Tests\Feature\Modules\Engagement;

use CodeIgniter\Test\DatabaseTestTrait;
use Common\Authorization\ActorContext;
use Modules\Engagement\Config\Services as EngagementServices;
use Modules\Engagement\Domain\Enums\WishlistVisibility;
use Tests\Support\Engagement\EngagementTestDatabase;
use Tests\Support\Table;
use Tests\Support\TestCase;

/**
 * TEMPORARY DIAGNOSTIC LANE (remove once the HTTP-lane failures are
 * explained): runs the SubmitReview / UpdateWishlistVisibility commands
 * DIRECTLY against the real shared schema with a real actor — bypassing
 * the HTTP layer — so any command-layer exception surfaces verbatim in
 * the failure output (the controller's buyer-safe generic catch hides
 * the class/message from the feature lane).
 */
final class CommandDiagnosticsTest extends TestCase
{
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

    private function stageUser(): int
    {
        helper('auth');

        $users  = model(\CodeIgniter\Shield\Models\UserModel::class);
        $suffix = bin2hex(random_bytes(4));

        $user = new \CodeIgniter\Shield\Entities\User();
        $user->fill([
            'username' => 'eng_diag_' . $suffix,
            'email'    => 'eng_diag_' . $suffix . '@example.test',
            'password' => 'Secret1234!',
        ]);
        $users->save($user);

        return (int) $users->getInsertID();
    }

    public function testSubmitReviewDirectCommand(): void
    {
        $productId = EngagementTestDatabase::publishedProduct('eng-diag-submit');
        $buyerId   = $this->stageUser();
        EngagementTestDatabase::activeEntitlement($buyerId, $productId);

        $actor = new ActorContext($buyerId, 'buyer@example.test', ['buyer'], [], 'req_diag');

        try {
            $reviewId = EngagementServices::submitReview()->handle(
                $actor,
                $productId,
                4,
                null,
                'Diagnostic review body long enough for the lane.',
            );

            $row = db()->table('reviews')->where('id', $reviewId)->get()->getRowArray();

            self::assertNotNull($row, 'review row must exist after direct command');
            self::assertSame('pending', $row['status']);
        } catch (\Throwable $t) {
            self::fail(sprintf(
                '[DIAG submit] %s: %s @ %s:%d | trace: %s',
                get_class($t),
                $t->getMessage(),
                basename((string) $t->getFile()),
                $t->getLine(),
                substr($t->getTraceAsString(), 0, 1500),
            ));
        }
    }

    public function testUpdateWishlistVisibilityDirectCommand(): void
    {
        $ownerId    = $this->stageUser();
        $wishlistId = EngagementTestDatabase::wishlist($ownerId, 'Diag list', ['visibility' => 'public']);

        $actor = new ActorContext($ownerId, 'owner@example.test', ['buyer'], [], 'req_diag');

        try {
            EngagementServices::updateWishlistVisibility()->handle(
                $actor,
                $wishlistId,
                WishlistVisibility::PRIVATE,
            );

            $row = db()->table('wishlists')->select('visibility')->where('id', $wishlistId)->get()->getRowArray();

            self::assertSame('private', $row['visibility'] ?? null, 'visibility must persist after direct command');
        } catch (\Throwable $t) {
            self::fail(sprintf(
                '[DIAG visibility] %s: %s @ %s:%d | trace: %s',
                get_class($t),
                $t->getMessage(),
                basename((string) $t->getFile()),
                $t->getLine(),
                substr($t->getTraceAsString(), 0, 1500),
            ));
        }
    }
}
