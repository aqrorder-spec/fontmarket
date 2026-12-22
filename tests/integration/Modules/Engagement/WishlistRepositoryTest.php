<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Engagement;

use CodeIgniter\Test\DatabaseTestTrait;
use Modules\Engagement\Domain\Entities\Wishlist;
use Modules\Engagement\Domain\Entities\WishlistItem;
use Modules\Engagement\Infrastructure\Models\WishlistItemModel;
use Modules\Engagement\Infrastructure\Models\WishlistModel;
use Modules\Engagement\Infrastructure\Repositories\DatabaseWishlistRepository;
use Tests\Support\Engagement\EngagementTestDatabase;
use Tests\Support\Table;
use Tests\Support\TestCase;

/**
 * Wishlist repository over the real SQLite schema (PRD §6.11;
 * ADR-0026 §7): insert round-trips, owner-scoped listing, the
 * UNIQUE(wishlist, product) pair floor, idempotent removal, and the
 * containsProduct presence flag.
 *
 * @covers ENG-004 ENG-005
 */
final class WishlistRepositoryTest extends TestCase
{
    use DatabaseTestTrait;

    protected $migrate     = false;
    protected $migrateOnce = false;
    protected $refresh     = false;
    protected $namespace   = null;

    private DatabaseWishlistRepository $wishlists;

    private int $productId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->productId = EngagementTestDatabase::publishedProduct('eng-int-wishlist-product');
        $this->wishlists = new DatabaseWishlistRepository(new WishlistModel(), new WishlistItemModel());

        db()->table('wishlist_items')->truncate();
        db()->table('wishlists')->truncate();
    }

    protected function tearDown(): void
    {
        Table::truncateMaster();

        parent::tearDown();
    }

    public function testInsertDefaultsToPrivate(): void
    {
        EngagementTestDatabase::user(120);

        $stored = $this->wishlists->insert(Wishlist::create(120, 'Display faces'));

        self::assertNotNull($stored->id);
        self::assertSame('private', $stored->visibility->value);
        self::assertSame(120, $stored->ownerId);
    }

    public function testOwnerListingIsScopedAndNewestFirst(): void
    {
        EngagementTestDatabase::user(121);
        EngagementTestDatabase::user(122);

        $this->wishlists->insert(Wishlist::create(121, 'First list'));
        $second = $this->wishlists->insert(Wishlist::create(121, 'Second list'));
        $this->wishlists->insert(Wishlist::create(122, 'Other buyer list'));

        $rows = $this->wishlists->listForOwner(121, 1, 20);

        self::assertCount(2, $rows, 'owner-scoped only');
        self::assertSame((int) $second->id, (int) $rows[0]->id, 'newest first');
        self::assertSame(2, $this->wishlists->countForOwner(121));
    }

    public function testUniquePairConstraintEnforcesTheItemPolicy(): void
    {
        EngagementTestDatabase::user(123);

        $wishlist = $this->wishlists->insert(Wishlist::create(123, 'Pair list'));

        $this->wishlists->insertItem(WishlistItem::add((int) $wishlist->id, $this->productId));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('constraint');

        $this->wishlists->insertItem(WishlistItem::add((int) $wishlist->id, $this->productId));
    }

    public function testRemoveDeletesOnlyTheTargetPair(): void
    {
        EngagementTestDatabase::user(124);
        $otherProduct = EngagementTestDatabase::publishedProduct('eng-int-wishlist-product-2');

        $wishlist = $this->wishlists->insert(Wishlist::create(124, 'Removal list'));

        $wishlistId = (int) $wishlist->id;
        $this->wishlists->insertItem(WishlistItem::add($wishlistId, $this->productId));
        $this->wishlists->insertItem(WishlistItem::add($wishlistId, $otherProduct));

        $this->wishlists->removeItem($wishlistId, $this->productId);

        self::assertFalse($this->wishlists->containsProduct($wishlistId, $this->productId));
        self::assertTrue($this->wishlists->containsProduct($wishlistId, $otherProduct));
        self::assertSame(1, $this->wishlists->countItems($wishlistId));
    }

    public function testVisibilityUpdatePersists(): void
    {
        EngagementTestDatabase::user(125);

        $wishlist = $this->wishlists->insert(Wishlist::create(125, 'Shared list'));

        $this->wishlists->updateMeta($wishlist->withVisibility(
            \Modules\Engagement\Domain\Enums\WishlistVisibility::PUBLIC,
        ));

        self::assertSame('public', $this->wishlists->find((int) $wishlist->id)->visibility->value);
    }
}
