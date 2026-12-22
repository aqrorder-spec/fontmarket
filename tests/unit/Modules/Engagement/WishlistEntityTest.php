<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Engagement;

use InvalidArgumentException;
use Modules\Engagement\Domain\Entities\Wishlist;
use Modules\Engagement\Domain\Entities\WishlistItem;
use Modules\Engagement\Domain\Enums\WishlistVisibility;
use Modules\Engagement\Domain\Policies\WishlistVisibilityPolicy;
use Tests\Support\TestCase;

/**
 * Wishlist entity + visibility policy invariants (PRD §6.11: "Wishlist
 * hanya dapat dibaca pemilik akun kecuali dibuka sebagai public
 * collection"; ADR-0026 §7): PRIVATE default, owner-only private reads,
 * anonymous-readable public reads, ownership immutability, and the
 * reference-only item shape (no product truth).
 *
 * @covers ENG-004 ENG-005
 */
final class WishlistEntityTest extends TestCase
{
    private const OWNER = 77;

    public function testCreateDefaultsToPrivate(): void
    {
        $wishlist = Wishlist::create(self::OWNER, 'Serif favorites');

        self::assertSame(WishlistVisibility::PRIVATE, $wishlist->visibility);
        self::assertSame('Serif favorites', $wishlist->name);
        self::assertTrue($wishlist->isOwnedBy(self::OWNER));
        self::assertFalse($wishlist->isOwnedBy(78));
    }

    public function testEmptyNameIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Wishlist::create(self::OWNER, '   ');
    }

    public function testPrivateWishlistIsReadableByTheOwnerOnly(): void
    {
        $wishlist = Wishlist::create(self::OWNER, 'Private picks');

        self::assertTrue($wishlist->canBeViewedBy(self::OWNER));
        self::assertFalse($wishlist->canBeViewedBy(78));
        self::assertFalse($wishlist->canBeViewedBy(null));
    }

    public function testPublicWishlistIsReadableByAnyone(): void
    {
        $wishlist = Wishlist::create(self::OWNER, 'Shared picks')->withVisibility(WishlistVisibility::PUBLIC);

        self::assertTrue($wishlist->canBeViewedBy(self::OWNER));
        self::assertTrue($wishlist->canBeViewedBy(78));
        self::assertTrue($wishlist->canBeViewedBy(null));
    }

    public function testReClosingAMadePublicWishlistHidesItAgain(): void
    {
        $wishlist = Wishlist::create(self::OWNER, 'Re-closed picks')
            ->withVisibility(WishlistVisibility::PUBLIC)
            ->withVisibility(WishlistVisibility::PRIVATE);

        self::assertFalse($wishlist->canBeViewedBy(78));
        self::assertFalse($wishlist->canBeViewedBy(null));
    }

    public function testRenameKeepsOwnershipAndVisibility(): void
    {
        $wishlist = Wishlist::create(self::OWNER, 'Old name')
            ->withVisibility(WishlistVisibility::PUBLIC)
            ->rename('New name');

        self::assertSame('New name', $wishlist->name);
        self::assertSame(self::OWNER, $wishlist->ownerId);
        self::assertSame(WishlistVisibility::PUBLIC, $wishlist->visibility);
    }

    public function testPolicyMirrorsTheEntityDecision(): void
    {
        self::assertTrue(WishlistVisibilityPolicy::canView(WishlistVisibility::PRIVATE, self::OWNER, self::OWNER));
        self::assertFalse(WishlistVisibilityPolicy::canView(WishlistVisibility::PRIVATE, self::OWNER, 78));
        self::assertFalse(WishlistVisibilityPolicy::canView(WishlistVisibility::PRIVATE, self::OWNER, null));
        self::assertTrue(WishlistVisibilityPolicy::canView(WishlistVisibility::PUBLIC, self::OWNER, null));
    }

    public function testItemCarriesOnlyTheReference(): void
    {
        $item = WishlistItem::add(9, 501);

        self::assertSame(9, $item->wishlistId);
        self::assertSame(501, $item->productId);
        self::assertSame(['wishlist_id' => 9, 'product_id' => 501], $item->toInsertRow());
    }
}
