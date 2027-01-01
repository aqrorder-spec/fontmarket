<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Catalog;

use CodeIgniter\Test\DatabaseTestTrait;
use Common\Authorization\ActorContext;
use Common\Authorization\Permissions;
use Modules\Catalog\Application\Commands\ArchiveProduct;
use Modules\Catalog\Application\Commands\ResolveSuspension;
use Modules\Catalog\Application\Commands\SuspendProduct;
use Modules\Catalog\Application\Commands\SubmitProductForReview;
use Modules\Catalog\Application\Commands\DecideProduct;
use Modules\Catalog\Application\Commands\PickUpProductForReview;
use Modules\Catalog\Application\Commands\PublishProduct;
use Modules\Catalog\Domain\Enums\ProductStatus;
use Modules\Catalog\Infrastructure\DatabaseProvider;
use Modules\Notification\Database\Migrations\CreateNotificationTables;
use Modules\Notification\Infrastructure\Outbox\DatabaseOutbox;
use Tests\Support\Catalog\CatalogCommandsFactory;
use Tests\Support\Catalog\CatalogTestDatabase;
use Tests\Support\Catalog\FixedClock;
use Tests\Support\Catalog\SpyAuditWriter;
use Tests\Support\Table;
use Tests\Support\TestCase;

/**
 * PM-RIDER-03 (PM-AUD-03 PM3-CAT-03, 2027-01-01): the three public-
 * visibility transitions — Suspend / ResolveSuspension / Archive — emit
 * their outbox events through the REAL DatabaseOutbox on the REAL
 * staged schema (row-level evidence, the row the future indexed engine's
 * trigger would consume; the source-scan gate MinimumEventCoverageTest
 * never proved a row). Each lane walks the product to the required
 * starting status through the REAL state machine, drives the transition,
 * and asserts exactly ONE pending outbox_events row carrying the event
 * name, the aggregate id, the payload contract — and nothing when the
 * command fails.
 *
 * @covers PM3-CAT-03
 */
final class PublicVisibilityEventRowsTest extends TestCase
{
    use DatabaseTestTrait;

    protected $migrate     = false;
    protected $migrateOnce = false;
    protected $refresh     = false;
    protected $namespace   = null;

    private const OWNER     = 7;
    private const MODERATOR = 8;

    protected function setUp(): void
    {
        parent::setUp();

        CatalogTestDatabase::stageAll([self::OWNER, self::MODERATOR]);

        if (! Table::exists('outbox_events')) {
            (new CreateNotificationTables())->up();
        }

        Table::clear('outbox_events');
    }

    protected function tearDown(): void
    {
        Table::clear('outbox_events');

        parent::tearDown();
    }

    public function testSuspendAppendsTheProductSuspendedRow(): void
    {
        $productId = $this->stagePublishedProduct('pmr03-suspend');

        (new SuspendProduct(
            DatabaseProvider::productRepository(),
            CatalogCommandsFactory::recordVersion(),
            $this->outbox(),
            new SpyAuditWriter(),
        ))->handle($this->moderatorActor(), $productId, 'Fake targeted glyph shapes.');

        $row = $this->singleRow('catalog.product_suspended', $productId);

        $payload = $this->payloadOf($row);

        self::assertSame(self::OWNER, $payload['creator_id'], 'The payload contract carries the creator.');
        self::assertTrue($payload['reason_present'] === true, 'reason_present is the contract; the text never rides the payload.');
        self::assertSame('pending', $row['status'], 'The row waits for the drain — inside the business transaction it was appended.');
        self::assertSame('catalog', $row['source_module']);
        self::assertSame(1, (int) $row['schema_version']);
    }

    public function testResolveSuspensionAppendsTheResolutionRowCarryingTheTarget(): void
    {
        $productId = $this->stagePublishedProduct('pmr03-resolve');

        $suspend = new SuspendProduct(
            DatabaseProvider::productRepository(),
            CatalogCommandsFactory::recordVersion(),
            $this->outbox(),
            new SpyAuditWriter(),
        );
        $suspend->handle($this->moderatorActor(), $productId, 'Fake targeted glyph shapes.');

        Table::clear('outbox_events');

        (new ResolveSuspension(
            DatabaseProvider::productRepository(),
            CatalogCommandsFactory::recordVersion(),
            $this->outbox(),
            new SpyAuditWriter(),
        ))->handle($this->moderatorActor(), $productId, ProductStatus::PUBLISHED, 'Legitimate after all.');

        $row = $this->singleRow('catalog.product_suspension_resolved', $productId);

        $payload = $this->payloadOf($row);

        self::assertSame('published', $payload['to'], 'The payload carries the resolution target — the indexed engine discriminator.');
        self::assertSame(self::OWNER, $payload['creator_id']);
    }

    public function testArchiveAppendsTheProductArchivedRow(): void
    {
        $productId = $this->stagePublishedProduct('pmr03-archive');

        (new ArchiveProduct(
            DatabaseProvider::productRepository(),
            CatalogCommandsFactory::recordVersion(),
            $this->outbox(),
            new SpyAuditWriter(),
            new FixedClock(),
        ))->handle($this->ownerActor(), $productId, 'Retired from the catalog.');

        $row = $this->singleRow('catalog.product_archived', $productId);

        $payload = $this->payloadOf($row);

        self::assertSame(self::OWNER, $payload['creator_id']);
        self::assertNotNull($payload['archived_at'], 'The governance stamp rides the payload contract.');
    }

    /**
     * The events ride the BUSINESS transaction: a failing audit write
     * inside the boundary must leave NO outbox row (invariant 15 — the
     * PM-RIDER-02 boundary posture extended to the new emissions).
     */
    public function testAFailingAuditWriteLeavesNoOutboxRow(): void
    {
        $productId = $this->stagePublishedProduct('pmr03-archive-rollback');

        $command = new ArchiveProduct(
            DatabaseProvider::productRepository(),
            CatalogCommandsFactory::recordVersion(),
            $this->outbox(),
            new class () implements \Common\Contracts\AuditWriterInterface {
                public function record(
                    string $action,
                    string $targetType,
                    int|string|null $targetId,
                    array $context = [],
                ): void {
                    throw new \RuntimeException('audit_logs insert failed (event lane)');
                }
            },
            new FixedClock(),
        );

        try {
            $command->handle($this->ownerActor(), $productId);
            self::fail('The failing audit write must roll the archive back.');
        } catch (\RuntimeException $failure) {
            self::assertSame('audit_logs insert failed (event lane)', $failure->getMessage());
        }

        self::assertSame(
            0,
            db()->table('outbox_events')->where('event_name', 'catalog.product_archived')->countAllResults(),
            'The outbox row rolls back with the business write — the event never outruns the transition.',
        );
        self::assertSame('published', $this->productStatus($productId), 'The transition itself rolled back too.');
    }

    // ----------------------------------------------------------------
    // Staging + helpers (the ModerationWorkflowTest walk, compressed)
    // ----------------------------------------------------------------

    private function stagePublishedProduct(string $slug): int
    {
        $familyId  = CatalogTestDatabase::family(sprintf('%s Family', $slug));
        $productId = CatalogTestDatabase::product(self::OWNER, $familyId, $slug, 'draft');

        $submit = new SubmitProductForReview(
            DatabaseProvider::productRepository(),
            CatalogCommandsFactory::recordVersion(),
            $this->outbox(),
            new SpyAuditWriter(),
        );
        $submit->handle($this->ownerActor(), $productId);

        (new PickUpProductForReview(
            DatabaseProvider::productRepository(),
            CatalogCommandsFactory::recordVersion(),
            new SpyAuditWriter(),
        ))->handle($this->moderatorActor(), $productId);

        (new DecideProduct(
            DatabaseProvider::productRepository(),
            CatalogCommandsFactory::recordVersion(),
            $this->outbox(),
            new SpyAuditWriter(),
        ))->handle($this->moderatorActor(), $productId, ProductStatus::APPROVED);

        (new PublishProduct(
            DatabaseProvider::productRepository(),
            CatalogCommandsFactory::recordVersion(),
            $this->outbox(),
            new SpyAuditWriter(),
            new FixedClock(),
        ))->handle($this->ownerActor(), $productId);

        return $productId;
    }

    private function outbox(): DatabaseOutbox
    {
        return new DatabaseOutbox(db(), new FixedClock());
    }

    /**
     * @return array<string, mixed>
     */
    private function singleRow(string $eventName, int $productId): array
    {
        $rows = db()->table('outbox_events')
            ->where('event_name', $eventName)
            ->get()
            ->getResultArray();

        self::assertCount(1, $rows, sprintf('Exactly one %s row for product %d.', $eventName, $productId));
        self::assertSame((string) $productId, $rows[0]['aggregate_id'], 'The aggregate id is the product id.');

        return $rows[0];
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function payloadOf(array $row): array
    {
        $payload = json_decode((string) $row['payload'], true);

        self::assertIsArray($payload, 'The payload contract decodes.');
        self::assertSame((int) $row['aggregate_id'], $payload['product_id'], 'The payload carries the product id.');

        return $payload;
    }

    private function productStatus(int $productId): string
    {
        return (string) db()->table('products')->where('id', $productId)->limit(1)->get()->getRowArray()['status'];
    }

    private function ownerActor(): ActorContext
    {
        return new ActorContext(
            self::OWNER,
            'pmr03-owner@example.test',
            ['creator'],
            [Permissions::CATALOG_PRODUCTS_MANAGE],
            'pm_rider_03_events',
        );
    }

    private function moderatorActor(): ActorContext
    {
        return new ActorContext(
            self::MODERATOR,
            'pmr03-moderator@example.test',
            ['moderator'],
            [Permissions::MODERATION_PRODUCTS_SUSPEND, Permissions::MODERATION_PRODUCTS_DECIDE],
            'pm_rider_03_events',
        );
    }
}
