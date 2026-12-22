<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Engagement;

use Common\Authorization\ActorContext;
use Common\Authorization\AuthorizationDeniedException;
use Modules\Engagement\Application\Commands\AddWishlistItem;
use Modules\Engagement\Application\Commands\CreateWishlist;
use Modules\Engagement\Application\Commands\RemoveWishlistItem;
use Modules\Engagement\Application\Commands\UpdateWishlistVisibility;
use Modules\Engagement\Domain\Enums\WishlistVisibility;
use Modules\Engagement\Domain\Exceptions\DuplicateWishlistItem;
use Modules\Engagement\Domain\Exceptions\ProductNotWishListable;
use Modules\Engagement\Domain\Exceptions\WishlistAccessDenied;
use Tests\Support\Engagement\InMemoryWishlistRepository;
use Tests\Support\Engagement\SpyAuditWriter;
use Tests\Support\Engagement\StubCatalogCardsQuery;
use Tests\Support\TestCase;

/**
 * Wishlist command lanes over the in-memory fakes (PRD §6.11;
 * ADR-0026 §7): server-side ownership on every mutation (owner_id
 * never arrives from POST data), the published-product floor through
 * the Catalog seam, duplicate pair refusal, idempotent removal, and
 * the audited visibility switch.
 *
 * @covers ENG-004 ENG-005
 */
final class WishlistCommandsTest extends TestCase
{
    private const OWNER  = 77;
    private const OTHER  = 88;
    private const PRODUCT = 501;

    private InMemoryWishlistRepository $wishlists;

    private SpyAuditWriter $audit;

    protected function setUp(): void
    {
        parent::setUp();

        $this->wishlists = new InMemoryWishlistRepository();
        $this->audit     = new SpyAuditWriter();
    }

    private function actor(int $userId): ActorContext
    {
        return new ActorContext($userId, 'buyer@example.test', ['buyer'], [], 'req_eng');
    }

    private function stagedWishlist(int $ownerId = self::OWNER): int
    {
        $wishlist = $this->wishlists->insert(
            \Modules\Engagement\Domain\Entities\Wishlist::create($ownerId, 'Fixture list'),
        );

        return (int) $wishlist->id;
    }

    public function testCreateDefaultsToPrivateAndIsAudited(): void
    {
        $wishlistId = (new CreateWishlist($this->wishlists, $this->audit))
            ->handle($this->actor(self::OWNER), 'Serif favorites');

        $stored = $this->wishlists->find($wishlistId);

        self::assertSame(WishlistVisibility::PRIVATE, $stored->visibility);
        self::assertSame('engagement.wishlist_created', $this->audit->actions()[0]);
        self::assertSame('private', $this->audit->records[0]['context']['visibility']);
    }

    public function testAddRequiresAPublishedProduct(): void
    {
        $wishlistId = $this->stagedWishlist();

        // No card staged for PRODUCT 501 — the Catalog seam resolves null.
        $commands = new AddWishlistItem($this->wishlists, new StubCatalogCardsQuery(), $this->audit);

        $this->expectException(ProductNotWishListable::class);

        $commands->handle($this->actor(self::OWNER), $wishlistId, self::PRODUCT);
    }

    public function testOwnerAddsAPublishedProductAndTheAuditRecordsIt(): void
    {
        $wishlistId = $this->stagedWishlist();

        (new AddWishlistItem(
            $this->wishlists,
            new StubCatalogCardsQuery([self::PRODUCT => StubCatalogCardsQuery::card(self::PRODUCT)]),
            $this->audit,
        ))->handle($this->actor(self::OWNER), $wishlistId, self::PRODUCT);

        self::assertTrue($this->wishlists->containsProduct($wishlistId, self::PRODUCT));
        self::assertSame('engagement.wishlist_item_added', $this->audit->actions()[0]);
    }

    public function testAnotherBuyerCannotAddToSomeoneElsesWishlist(): void
    {
        $wishlistId = $this->stagedWishlist(self::OWNER);

        $this->expectException(AuthorizationDeniedException::class);

        (new AddWishlistItem(
            $this->wishlists,
            new StubCatalogCardsQuery([self::PRODUCT => StubCatalogCardsQuery::card(self::PRODUCT)]),
            $this->audit,
        ))->handle($this->actor(self::OTHER), $wishlistId, self::PRODUCT);
    }

    public function testDuplicatePairIsRefused(): void
    {
        $wishlistId = $this->stagedWishlist();
        $commands   = new AddWishlistItem(
            $this->wishlists,
            new StubCatalogCardsQuery([self::PRODUCT => StubCatalogCardsQuery::card(self::PRODUCT)]),
            $this->audit,
        );

        $commands->handle($this->actor(self::OWNER), $wishlistId, self::PRODUCT);

        $this->expectException(DuplicateWishlistItem::class);

        $commands->handle($this->actor(self::OWNER), $wishlistId, self::PRODUCT);
    }

    public function testRemoveIsIdempotent(): void
    {
        $wishlistId = $this->stagedWishlist();
        $commands   = new AddWishlistItem(
            $this->wishlists,
            new StubCatalogCardsQuery([self::PRODUCT => StubCatalogCardsQuery::card(self::PRODUCT)]),
            $this->audit,
        );

        $commands->handle($this->actor(self::OWNER), $wishlistId, self::PRODUCT);

        $remove = new RemoveWishlistItem($this->wishlists, $this->audit);

        // First removal removes + audits; second is a silent no-op.
        $remove->handle($this->actor(self::OWNER), $wishlistId, self::PRODUCT);
        $remove->handle($this->actor(self::OWNER), $wishlistId, self::PRODUCT);

        self::assertFalse($this->wishlists->containsProduct($wishlistId, self::PRODUCT));
        // The audit sequence covers the staging add AND the single removal
        // (the second removal is idempotent and audits nothing).
        self::assertSame(
            ['engagement.wishlist_item_added', 'engagement.wishlist_item_removed'],
            $this->audit->actions(),
        );
    }

    public function testVisibilitySwitchIsAuditedAndIdempotent(): void
    {
        $wishlistId = $this->stagedWishlist();

        $switch = new UpdateWishlistVisibility($this->wishlists, $this->audit);

        $switch->handle($this->actor(self::OWNER), $wishlistId, WishlistVisibility::PUBLIC);
        $switch->handle($this->actor(self::OWNER), $wishlistId, WishlistVisibility::PUBLIC);

        self::assertSame('public', $this->wishlists->find($wishlistId)->visibility->value);
        self::assertSame(['engagement.wishlist_visibility_changed'], $this->audit->actions());
    }

    public function testAnotherBuyerCannotSwitchVisibility(): void
    {
        $wishlistId = $this->stagedWishlist(self::OWNER);

        $this->expectException(AuthorizationDeniedException::class);

        (new UpdateWishlistVisibility($this->wishlists, $this->audit))->handle(
            $this->actor(self::OTHER),
            $wishlistId,
            WishlistVisibility::PUBLIC,
        );
    }

    public function testUnknownWishlistIsAnAccessDenied(): void
    {
        $this->expectException(WishlistAccessDenied::class);

        (new UpdateWishlistVisibility($this->wishlists, $this->audit))->handle(
            $this->actor(self::OWNER),
            404,
            WishlistVisibility::PUBLIC,
        );
    }
}
