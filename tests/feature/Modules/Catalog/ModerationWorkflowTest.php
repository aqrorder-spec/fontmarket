<?php

declare(strict_types=1);

namespace Tests\Feature\Modules\Catalog;

use CodeIgniter\Test\DatabaseTestTrait;
use Common\Authorization\ActorContext;
use Common\Authorization\AuthorizationDeniedException;
use Common\Authorization\Permissions;
use Modules\Catalog\Application\Commands\DecideProduct;
use Modules\Catalog\Application\Commands\PublishProduct;
use Modules\Catalog\Application\Commands\ResolveSuspension;
use Modules\Catalog\Application\Commands\SubmitProductForReview;
use Modules\Catalog\Application\Commands\SuspendProduct;
use Modules\Catalog\Domain\Enums\ProductStatus;
use Modules\Catalog\Domain\Events\ProductApproved;
use Modules\Catalog\Domain\Events\ProductPublished;
use Modules\Catalog\Domain\Events\ProductRejected;
use Modules\Catalog\Domain\Events\ProductSubmittedForReview;
use Modules\Catalog\Domain\Exceptions\InvalidProductState;
use Modules\Catalog\Domain\Exceptions\ProductNotFound;
use Tests\Support\Catalog\CatalogCommandsFactory;
use Tests\Support\Catalog\CatalogTestDatabase;
use Tests\Support\Catalog\SpyAuditWriter;
use Tests\Support\Catalog\SpyOutbox;
use Tests\Support\TestCase;

/**
 * Moderation workflow end-to-end (CAT-007): draft → submitted →
 * under_review → approved → published with role gates, reason
 * discipline, outbox events, and the alternative edges (changes_requested
 * rework loop, reject, suspend → restore / back-to-review).
 *
 * @covers CAT-007 CAT-008
 */
final class ModerationWorkflowTest extends TestCase
{
    use DatabaseTestTrait;

    /**
     * @var list<string>|string
     */
    protected $namespace = 'Modules\Catalog';

    private const CREATOR    = 7;
    private const MODERATOR  = 2;
    private const DECIDE_ONLY_MODERATOR = 5;
    private const BYSTANDER  = 9;

    private SpyOutbox $outbox;

    private SpyAuditWriter $audit;

    private int $productId;

    protected function setUp(): void
    {
        parent::setUp();

        CatalogTestDatabase::stage([
            self::CREATOR, self::MODERATOR, self::DECIDE_ONLY_MODERATOR, self::BYSTANDER,
        ]);

        $familyId = CatalogTestDatabase::family('Workflow Family');

        $this->productId = CatalogTestDatabase::product(self::CREATOR, $familyId, 'wf-product', 'draft');

        $this->outbox = new SpyOutbox();
        $this->audit  = new SpyAuditWriter();
    }

    public function testFullLifecycleWalk(): void
    {
        $submitted = $this->submit()->handle($this->creator(), $this->productId);
        self::assertSame(ProductStatus::SUBMITTED->value, $submitted->statusValue());

        $inReview = CatalogCommandsFactory::pickUpProductForReview($this->audit)
            ->handle($this->moderator(), $this->productId);
        self::assertSame(ProductStatus::UNDER_REVIEW->value, $inReview->statusValue());

        $approved = $this->decide()->handle(
            $this->moderator(),
            $this->productId,
            ProductStatus::APPROVED,
            'Solid catalog evidence.',
        );
        self::assertSame(ProductStatus::APPROVED->value, $approved->statusValue());

        $published = $this->publish()->handle($this->creator(), $this->productId);
        self::assertSame(ProductStatus::PUBLISHED->value, $published->statusValue());
        self::assertSame('2026-12-18 12:00:00', $published->publishedAt, 'Governance stamp: publish date (PRD §6.3).');

        // Product becomes publicly visible only at published (CAT-007).
        $row = db()->table('products')->select('status')->where('id', $this->productId)->get()->getRowArray();

        self::assertSame('published', (string) $row['status']);
    }

    public function testLifecycleEmitsTheThreeDomainEventsWithVersionedPayloads(): void
    {
        $this->submit()->handle($this->creator(), $this->productId);
        CatalogCommandsFactory::pickUpProductForReview($this->audit)->handle($this->moderator(), $this->productId);
        $approved = $this->decide()->handle($this->moderator(), $this->productId, ProductStatus::APPROVED);
        $published = $this->publish()->handle($this->creator(), $this->productId);

        self::assertSame(
            [
                'catalog.product_submitted_for_review',
                'catalog.product_approved',
                'catalog.product_published',
            ],
            $this->outbox->eventNames(),
        );

        [$submittedEvent, $approvedEvent, $publishedEvent] = $this->outbox->events;

        self::assertInstanceOf(ProductSubmittedForReview::class, $submittedEvent);
        self::assertSame($this->productId, $submittedEvent->aggregateId());
        self::assertSame(
            ['product_id' => $this->productId, 'creator_id' => self::CREATOR, 'version' => 2],
            $submittedEvent->payload(),
        );
        self::assertSame(1, $submittedEvent->schemaVersion);

        self::assertInstanceOf(ProductApproved::class, $approvedEvent);
        self::assertSame(
            ['product_id' => $this->productId, 'creator_id' => self::CREATOR, 'version' => $approved->version],
            $approvedEvent->payload(),
        );

        self::assertInstanceOf(ProductPublished::class, $publishedEvent);
        self::assertSame(
            ['product_id' => $this->productId, 'creator_id' => self::CREATOR, 'version' => $published->version],
            $publishedEvent->payload(),
        );

        // Invariant 13: privileged steps are audited.
        foreach ([
            'catalog.product_submitted',
            'catalog.product_decided',
            'catalog.product_published',
        ] as $action) {
            self::assertContains($action, $this->audit->actions());
        }
    }

    public function testOnlyDecidersMayDecide(): void
    {
        $this->submit()->handle($this->creator(), $this->productId);
        CatalogCommandsFactory::pickUpProductForReview($this->audit)->handle($this->moderator(), $this->productId);

        $this->expectException(AuthorizationDeniedException::class);

        $this->decide()->handle(
            $this->bystander(),
            $this->productId,
            ProductStatus::APPROVED,
        );
    }

    public function testCreatorCannotModerateTheirOwnProduct(): void
    {
        $this->submit()->handle($this->creator(), $this->productId);
        CatalogCommandsFactory::pickUpProductForReview($this->audit)->handle($this->moderator(), $this->productId);

        $this->expectException(AuthorizationDeniedException::class);

        $this->decide()->handle(
            $this->creator(),
            $this->productId,
            ProductStatus::APPROVED,
        );
    }

    public function testRejectAndChangesRequestedRequireAReason(): void
    {
        $this->submit()->handle($this->creator(), $this->productId);
        CatalogCommandsFactory::pickUpProductForReview($this->audit)->handle($this->moderator(), $this->productId);

        foreach ([ProductStatus::REJECTED, ProductStatus::CHANGES_REQUESTED] as $target) {
            try {
                $this->decide()->handle($this->moderator(), $this->productId, $target, '');
                $this->fail('InvalidProductState was expected (reason required).');
            } catch (InvalidProductState $exception) {
                self::assertStringContainsString('reason is required', $exception->getMessage());
            }
        }
    }

    public function testReasonIsStoredOnTheVersionHistoryRow(): void
    {
        $this->submit()->handle($this->creator(), $this->productId);
        CatalogCommandsFactory::pickUpProductForReview($this->audit)->handle($this->moderator(), $this->productId);

        $this->decide()->handle(
            $this->moderator(),
            $this->productId,
            ProductStatus::REJECTED,
            'Glyph coverage incomplete.',
        );

        $row = db()->table('product_versions')
            ->where('product_id', $this->productId)
            ->orderBy('version', 'DESC')
            ->limit(1)
            ->get()
            ->getRowArray();

        self::assertSame('rejected', (string) $row['status']);
        self::assertSame('Glyph coverage incomplete.', (string) $row['reason'], 'PRD §6.3 note: reason stored in history.');
        self::assertSame('2', (string) $row['changed_by'], 'Deciding actor is recorded.');
    }

    public function testRejectedDecisionEmitsProductRejectedThroughTheOutbox(): void
    {
        $this->submit()->handle($this->creator(), $this->productId);
        CatalogCommandsFactory::pickUpProductForReview($this->audit)->handle($this->moderator(), $this->productId);

        $rejected = $this->decide()->handle(
            $this->moderator(),
            $this->productId,
            ProductStatus::REJECTED,
            'Glyph coverage incomplete.',
        );

        // §6.12 minimum name moderation.product_rejected is reachable via
        // the NAME_MAP rename (catalog.product_rejected → ProductRejected).
        self::assertSame(
            ['catalog.product_submitted_for_review', 'catalog.product_rejected'],
            $this->outbox->eventNames(),
        );

        [$submittedEvent, $rejectedEvent] = $this->outbox->events;

        self::assertInstanceOf(ProductRejected::class, $rejectedEvent);
        self::assertSame($this->productId, $rejectedEvent->aggregateId());
        self::assertSame(
            [
                'product_id' => $this->productId,
                'creator_id' => self::CREATOR,
                'version'    => $rejected->version,
                'reason'     => 'Glyph coverage incomplete.',
            ],
            $rejectedEvent->payload(),
        );
    }

    public function testChangesRequestedReworkLoop(): void
    {
        $this->submit()->handle($this->creator(), $this->productId);
        CatalogCommandsFactory::pickUpProductForReview($this->audit)->handle($this->moderator(), $this->productId);
        $this->decide()->handle(
            $this->moderator(),
            $this->productId,
            ProductStatus::CHANGES_REQUESTED,
            'Add Regular before resubmitting.',
        );

        // Creator edits while in changes_requested, then resubmits.
        CatalogCommandsFactory::addFontStyle($this->audit)->handle(
            $this->creator(),
            $this->productId,
            ['name' => 'Regular'],
        );

        $resubmitted = $this->submit()->handle($this->creator(), $this->productId, 'Rework complete.');

        self::assertSame(ProductStatus::SUBMITTED->value, $resubmitted->statusValue());
    }

    public function testDirectApprovalFromSubmittedIsRejected(): void
    {
        $this->submit()->handle($this->creator(), $this->productId);

        $this->expectException(InvalidProductState::class);

        $this->decide()->handle($this->moderator(), $this->productId, ProductStatus::APPROVED);
    }

    public function testPublishRequiresTheApprovedStateAndItsOwner(): void
    {
        $this->submit()->handle($this->creator(), $this->productId);

        $this->expectException(InvalidProductState::class);

        $this->publish()->handle($this->creator(), $this->productId);
    }

    public function testPublishIsDeniedForNonOwners(): void
    {
        $this->submit()->handle($this->creator(), $this->productId);
        CatalogCommandsFactory::pickUpProductForReview($this->audit)->handle($this->moderator(), $this->productId);
        $this->decide()->handle($this->moderator(), $this->productId, ProductStatus::APPROVED);

        $this->expectException(AuthorizationDeniedException::class);

        $this->publish()->handle($this->intruder(), $this->productId);
    }

    public function testOnlySuspendersMaySuspend(): void
    {
        $this->walkToPublished();

        $this->expectException(AuthorizationDeniedException::class);

        $this->suspend()->handle($this->decideOnlyModerator(), $this->productId, 'Policy breach.');
    }

    public function testSuspendRequiresAReasonAndHidesTheProduct(): void
    {
        $this->walkToPublished();

        try {
            $this->suspend()->handle($this->moderator(), $this->productId, '   ');
            $this->fail('InvalidProductState was expected (reason required).');
        } catch (InvalidProductState $exception) {
            self::assertStringContainsString('reason is required', $exception->getMessage());
        }

        $suspended = $this->suspend()->handle($this->moderator(), $this->productId, 'License terms mismatch.');

        self::assertSame(ProductStatus::SUSPENDED->value, $suspended->statusValue());

        $row = db()->table('products')->select('status')->where('id', $this->productId)->get()->getRowArray();

        self::assertSame('suspended', (string) $row['status'], 'Suspended products leave the public catalog (invariant 1).');
    }

    public function testSuspensionResolvesBackToReviewAndToPublished(): void
    {
        $this->walkToPublished();
        $this->suspend()->handle($this->moderator(), $this->productId, 'License terms mismatch.');

        $backToReview = $this->resolve()->handle(
            $this->moderator(),
            $this->productId,
            ProductStatus::UNDER_REVIEW,
            'Recheck requested.',
        );

        self::assertSame(ProductStatus::UNDER_REVIEW->value, $backToReview->statusValue());

        // Walk back to published and suspend again for the restore path.
        $this->decide()->handle($this->moderator(), $this->productId, ProductStatus::APPROVED);
        $this->publish()->handle($this->creator(), $this->productId);
        $this->suspend()->handle($this->moderator(), $this->productId, 'Second suspension.');

        $restored = $this->resolve()->handle(
            $this->moderator(),
            $this->productId,
            ProductStatus::PUBLISHED,
            'False positive.',
        );

        self::assertSame(ProductStatus::PUBLISHED->value, $restored->statusValue());
    }

    public function testResolveSuspensionIsDeniedForDecideOnlyModerators(): void
    {
        $this->walkToPublished();
        $this->suspend()->handle($this->moderator(), $this->productId, 'License terms mismatch.');

        $this->expectException(AuthorizationDeniedException::class);

        $this->resolve()->handle(
            $this->decideOnlyModerator(),
            $this->productId,
            ProductStatus::PUBLISHED,
            'Unauthorized restore attempt.',
        );
    }

    public function testUnknownProductIsNotFoundOnDecisions(): void
    {
        $this->expectException(ProductNotFound::class);

        $this->decide()->handle($this->moderator(), 424242, ProductStatus::APPROVED);
    }

    // ------------------------------------------------------------------
    // Walk helpers
    // ------------------------------------------------------------------

    private function submit(): SubmitProductForReview
    {
        return CatalogCommandsFactory::submitProductForReview($this->outbox, $this->audit);
    }

    private function decide(): DecideProduct
    {
        return CatalogCommandsFactory::decideProduct($this->outbox, $this->audit);
    }

    private function publish(): PublishProduct
    {
        return CatalogCommandsFactory::publishProduct($this->outbox, $this->audit);
    }

    private function suspend(): SuspendProduct
    {
        return CatalogCommandsFactory::suspendProduct($this->outbox, $this->audit);
    }

    private function resolve(): ResolveSuspension
    {
        return CatalogCommandsFactory::resolveSuspension($this->outbox, $this->audit);
    }

    private function walkToPublished(): void
    {
        $this->submit()->handle($this->creator(), $this->productId);
        CatalogCommandsFactory::pickUpProductForReview($this->audit)->handle($this->moderator(), $this->productId);
        $this->decide()->handle($this->moderator(), $this->productId, ProductStatus::APPROVED);
        $this->publish()->handle($this->creator(), $this->productId);
    }

    private function creator(): ActorContext
    {
        return $this->actorContext(
            self::CREATOR,
            ['creator'],
            [Permissions::CATALOG_PRODUCTS_MANAGE, Permissions::CATALOG_PRODUCTS_VIEW_OWN],
        );
    }

    private function moderator(): ActorContext
    {
        return $this->actorContext(
            self::MODERATOR,
            ['moderator'],
            [Permissions::MODERATION_PRODUCTS_DECIDE, Permissions::MODERATION_PRODUCTS_SUSPEND],
        );
    }

    private function decideOnlyModerator(): ActorContext
    {
        return $this->actorContext(
            self::DECIDE_ONLY_MODERATOR,
            ['moderator'],
            [Permissions::MODERATION_PRODUCTS_DECIDE],
        );
    }

    private function bystander(): ActorContext
    {
        return $this->actorContext(self::BYSTANDER, ['buyer'], [Permissions::CATALOG_PUBLIC_READ]);
    }

    private function intruder(): ActorContext
    {
        return $this->actorContext(self::BYSTANDER, ['creator'], [Permissions::CATALOG_PRODUCTS_MANAGE]);
    }
}
