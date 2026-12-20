<?php

declare(strict_types=1);

namespace Tests\Feature\Modules\Catalog;

use CodeIgniter\Test\DatabaseTestTrait;
use Common\Authorization\ActorContext;
use Common\Authorization\AuthorizationDeniedException;
use Common\Authorization\Permissions;
use Modules\Catalog\Application\Commands\AttachProductToCollection;
use Modules\Catalog\Application\Commands\CreateCollection;
use Modules\Catalog\Application\Commands\DeleteCollection;
use Modules\Catalog\Application\Commands\DetachProductFromCollection;
use Modules\Catalog\Application\Commands\UpdateCollection;
use Modules\Catalog\Domain\Exceptions\CollectionNotFound;
use Modules\Catalog\Domain\Exceptions\InvalidCollection;
use Modules\Catalog\Domain\Exceptions\ProductNotFound;
use Tests\Support\Catalog\CatalogCommandsFactory;
use Tests\Support\Catalog\CatalogTestDatabase;
use Tests\Support\Catalog\SpyAuditWriter;
use Tests\Support\TestCase;

/**
 * Collection curation authorization (CAT-009): every curation command is
 * gated by CATALOG_COLLECTIONS_MANAGE (moderator/admin per
 * docs/permission-matrix.md). Creators and buyers are denied; guests are
 * denied. Positive paths create/update/attach/detach/delete with audit
 * records; unknown targets are CollectionNotFound/ProductNotFound; the
 * duplicate-attach rule is InvalidCollection.
 *
 * @covers CAT-009
 */
final class CollectionsAuthzTest extends TestCase
{
    use DatabaseTestTrait;

    /**
     * @var list<string>|string
     */
    protected $namespace = 'Modules\Catalog';

    private const MODERATOR = 2;
    private const CREATOR   = 7;
    private const BUYER     = 9;

    private SpyAuditWriter $audit;

    protected function setUp(): void
    {
        parent::setUp();

        CatalogTestDatabase::stage([self::MODERATOR, self::CREATOR, self::BUYER]);
        CatalogTestDatabase::ensureCollections();

        $this->audit = new SpyAuditWriter();
    }

    protected function tearDown(): void
    {
        \Tests\Support\Table::truncateMaster();

        parent::tearDown();
    }

    public function testCollectionManagerMayCreate(): void
    {
        $id = $this->create()->handle($this->collectionManager(), 'Editorial Picks', 'authz-editorial', 'Best of 2026');

        self::assertGreaterThan(0, $id);
        self::assertContains('catalog.collection_created', $this->audit->actions());
    }

    public function testCreatorCannotCurateCollections(): void
    {
        $this->expectException(AuthorizationDeniedException::class);

        $this->create()->handle($this->creator(), 'Creator Collection', 'authz-creator-collection');
    }

    public function testBuyerCannotCurateCollections(): void
    {
        $this->expectException(AuthorizationDeniedException::class);

        $this->create()->handle($this->buyer(), 'Buyer Collection', 'authz-buyer-collection');
    }

    public function testGuestsAreDenied(): void
    {
        $this->expectException(AuthorizationDeniedException::class);

        $this->create()->handle($this->actorContext(null, [], []), 'Guest Collection', 'authz-guest-collection');
    }

    public function testDuplicateSlugIsRejected(): void
    {
        $this->create()->handle($this->collectionManager(), 'First', 'authz-dup');

        $this->expectException(InvalidCollection::class);

        $this->create()->handle($this->collectionManager(), 'Second', 'authz-dup');
    }

    public function testUpdateTogglesVisibilityAndAudits(): void
    {
        $id = $this->create()->handle($this->collectionManager(), 'Toggle', 'authz-toggle');

        $this->update()->handle($this->collectionManager(), $id, 'Toggled', null, false);

        $row = db()->table('collections')->where('id', $id)->get()->getRowArray();

        self::assertSame('Toggled', (string) $row['title']);
        self::assertSame('0', (string) $row['is_visible'], 'Hiding keeps the row (curation edit, not delete).');
        self::assertContains('catalog.collection_updated', $this->audit->actions());
    }

    public function testUpdateUnknownCollectionIsNotFound(): void
    {
        $this->expectException(CollectionNotFound::class);

        $this->update()->handle($this->collectionManager(), 424242, 'Ghost', null, true);
    }

    public function testAttachValidatesTargetsAndDuplicates(): void
    {
        $collectionId = $this->create()->handle($this->collectionManager(), 'Attach Target', 'authz-attach');

        $family    = CatalogTestDatabase::family('Authz Attach Family');
        $productId = CatalogTestDatabase::product(self::CREATOR, $family, 'authz-attach-product', 'draft');

        // Pre-curation of a draft is a legitimate admin workflow.
        $this->attach()->handle($this->collectionManager(), $collectionId, $productId);

        self::assertContains('catalog.collection_product_attached', $this->audit->actions());

        // Duplicate attach is rejected.
        try {
            $this->attach()->handle($this->collectionManager(), $collectionId, $productId);
            self::fail('Attaching twice must be InvalidCollection.');
        } catch (InvalidCollection) {
            // expected
        }

        // Unknown product is ProductNotFound.
        try {
            $this->attach()->handle($this->collectionManager(), $collectionId, 987654);
            self::fail('Unknown product must be ProductNotFound.');
        } catch (ProductNotFound) {
            // expected
        }

        // Unknown collection is CollectionNotFound.
        try {
            $this->attach()->handle($this->collectionManager(), 424242, $productId);
            self::fail('Unknown collection must be CollectionNotFound.');
        } catch (CollectionNotFound) {
            // expected
        }
    }

    public function testDetachUnknownAttachmentIsRejected(): void
    {
        $collectionId = $this->create()->handle($this->collectionManager(), 'Detach Target', 'authz-detach');

        $family    = CatalogTestDatabase::family('Authz Detach Family');
        $productId = CatalogTestDatabase::product(self::CREATOR, $family, 'authz-detach-product');

        $this->expectException(InvalidCollection::class);

        $this->detach()->handle($this->collectionManager(), $collectionId, $productId);
    }

    public function testDetachRemovesTheMapRowOnly(): void
    {
        $collectionId = $this->create()->handle($this->collectionManager(), 'Detach Real', 'authz-detach-real');

        $family    = CatalogTestDatabase::family('Authz Detach Real Family');
        $productId = CatalogTestDatabase::product(self::CREATOR, $family, 'authz-detach-real-product');

        $this->attach()->handle($this->collectionManager(), $collectionId, $productId);
        $this->detach()->handle($this->collectionManager(), $collectionId, $productId);

        $mapRows = db()->table('collection_products')->where('collection_id', $collectionId)->get()->getResultArray();
        self::assertSame([], $mapRows);

        $productRow = db()->table('products')->where('id', $productId)->get()->getRowArray();
        self::assertNotNull($productRow, 'Detaching never touches the product row.');
        self::assertContains('catalog.collection_product_detached', $this->audit->actions());
    }

    public function testDeleteRequiresThePermissionAndCascades(): void
    {
        $collectionId = $this->create()->handle($this->collectionManager(), 'Doomed', 'authz-delete');

        $family    = CatalogTestDatabase::family('Authz Delete Family');
        $productId = CatalogTestDatabase::product(self::CREATOR, $family, 'authz-delete-product');

        $this->attach()->handle($this->collectionManager(), $collectionId, $productId);

        // A creator cannot delete it.
        try {
            $this->delete()->handle($this->creator(), $collectionId);
            self::fail('Creators must be denied the delete command.');
        } catch (AuthorizationDeniedException) {
            // expected
        }

        $this->delete()->handle($this->collectionManager(), $collectionId);

        self::assertNull(db()->table('collections')->where('id', $collectionId)->get()->getRowArray());
        self::assertSame([], db()->table('collection_products')->where('collection_id', $collectionId)->get()->getResultArray());
        self::assertContains('catalog.collection_deleted', $this->audit->actions());
    }

    private function create(): CreateCollection
    {
        return CatalogCommandsFactory::createCollection($this->audit);
    }

    private function update(): UpdateCollection
    {
        return CatalogCommandsFactory::updateCollection($this->audit);
    }

    private function delete(): DeleteCollection
    {
        return CatalogCommandsFactory::deleteCollection($this->audit);
    }

    private function attach(): AttachProductToCollection
    {
        return CatalogCommandsFactory::attachProductToCollection($this->audit);
    }

    private function detach(): DetachProductFromCollection
    {
        return CatalogCommandsFactory::detachProductFromCollection($this->audit);
    }

    private function collectionManager(): ActorContext
    {
        return $this->actorContext(self::MODERATOR, ['moderator'], [Permissions::CATALOG_COLLECTIONS_MANAGE]);
    }

    private function creator(): ActorContext
    {
        return $this->actorContext(self::CREATOR, ['creator'], [Permissions::CATALOG_PRODUCTS_MANAGE]);
    }

    private function buyer(): ActorContext
    {
        return $this->actorContext(self::BUYER, ['buyer'], [Permissions::CATALOG_PUBLIC_READ]);
    }
}
