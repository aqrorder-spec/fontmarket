<?php

declare(strict_types=1);

namespace Tests\Feature\Modules\Engagement;

use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\Engagement\EngagementTestDatabase;
use Tests\Support\Table;
use Tests\Support\TestCase;

/**
 * Wishlist flow over HTTP (PRD v2.2 §6.11; ADR-0026 §7): the buyer
 * creates a private wishlist, adds a published product, removes it,
 * opens the collection publicly, and — the security floors — another
 * buyer can neither mutate a foreign wishlist (IDOR) nor read a
 * private one (404 semantics: existence never leaks).
 *
 * @covers ENG-004 ENG-005
 */
final class WishlistFlowTest extends TestCase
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
     * @return array{0: int buyer user id, 1: int product id}
     */
    private function buyerWithProduct(string $slug): array
    {
        $productId = EngagementTestDatabase::publishedProduct($slug);
        $buyerId   = $this->stageUser();

        return [$buyerId, $productId];
    }

    public function testBuyerCreatesAPrivateWishlist(): void
    {
        $buyerId = $this->stageUser();
        $this->loginShieldUserById($buyerId);

        $result = $this->post('account/wishlists', $this->withCsrf([
            'name' => 'Serif favorites',
        ]));

        $result->assertStatus(302);

        $row = db()->table('wishlists')->where('owner_id', $buyerId)->get()->getRowArray();

        self::assertNotNull($row);
        self::assertSame('private', $row['visibility'], 'default visibility is PRIVATE');
        self::assertSame('Serif favorites', $row['name']);
    }

    public function testOwnerAddsAPublishedProductAndSeesItOnTheList(): void
    {
        [$buyerId, $productId] = $this->buyerWithProduct('eng-feat-wishlist-add');
        $this->loginShieldUserById($buyerId);

        $wishlistId = EngagementTestDatabase::wishlist($buyerId, 'Add list');

        $result = $this->post("wishlists/{$wishlistId}/items", $this->withCsrf([
            'product_id' => $productId,
        ]));

        $result->assertStatus(302);

        $count = db()->table('wishlist_items')
            ->where('wishlist_id', $wishlistId)
            ->where('product_id', $productId)
            ->countAllResults();

        self::assertSame(1, $count);
    }

    public function testUnpublishedProductCannotEnterAWishlist(): void
    {
        [$buyerId] = $this->buyerWithProduct('eng-feat-wishlist-unpublished');
        $this->loginShieldUserById($buyerId);

        $wishlistId = EngagementTestDatabase::wishlist($buyerId, 'Draft list');

        // Stage a DRAFT product through the raw staging helper.
        $draftProductId = $this->draftProduct('eng-feat-draft-product');

        $result = $this->post("wishlists/{$wishlistId}/items", $this->withCsrf([
            'product_id' => $draftProductId,
        ]));

        $result->assertStatus(302);
        $result->assertSessionHas('message', 'That font is not available for wishlists.');

        $count = db()->table('wishlist_items')->where('wishlist_id', $wishlistId)->countAllResults();

        self::assertSame(0, $count, 'an unpublished product never enters a wishlist');
    }

    public function testAnotherBuyerCannotAddToSomeoneElsesWishlist(): void
    {
        [$ownerId, $productId] = $this->buyerWithProduct('eng-feat-wishlist-idor');
        $wishlistId            = EngagementTestDatabase::wishlist($ownerId, 'Foreign list');

        $attackerId = $this->stageUser();
        $this->loginShieldUserById($attackerId);

        $result = $this->post("wishlists/{$wishlistId}/items", $this->withCsrf([
            'product_id' => $productId,
        ]));

        $result->assertStatus(302);

        $count = db()->table('wishlist_items')->where('wishlist_id', $wishlistId)->countAllResults();

        self::assertSame(0, $count, 'the mutation is refused server-side');
    }

    public function testPrivateWishlistIsA404ForStrangers(): void
    {
        [$ownerId, $productId] = $this->buyerWithProduct('eng-feat-wishlist-private');
        $wishlistId            = EngagementTestDatabase::wishlist($ownerId, 'Private list');
        EngagementTestDatabase::wishlistItem($wishlistId, $productId);

        $strangerId = $this->stageUser();
        $this->loginShieldUserById($strangerId);

        $result = $this->get("wishlists/{$wishlistId}");

        $result->assertStatus(404);
    }

    public function testPublicCollectionIsReadableByAGuest(): void
    {
        [$ownerId, $productId] = $this->buyerWithProduct('eng-feat-wishlist-public');
        $wishlistId            = EngagementTestDatabase::wishlist($ownerId, 'Shared list', ['visibility' => 'public']);
        EngagementTestDatabase::wishlistItem($wishlistId, $productId);

        $result = $this->get("wishlists/{$wishlistId}");

        $result->assertStatus(200);
        $result->assertSee('Shared list', 'h1');
        $result->assertSee('eng-feat-wishlist-public Display');
    }

    public function testVisibilitySwitchClosesTheCollectionAgain(): void
    {
        [$ownerId, $productId] = $this->buyerWithProduct('eng-feat-wishlist-switch');
        $wishlistId            = EngagementTestDatabase::wishlist($ownerId, 'Switch list', ['visibility' => 'public']);
        $this->loginShieldUserById($ownerId);

        $result = $this->post("wishlists/{$wishlistId}/visibility", $this->withCsrf([
            'visibility' => 'private',
        ]));

        $result->assertStatus(302);

        $this->resetAuthState();

        $guest = $this->get("wishlists/{$wishlistId}");
        $guest->assertStatus(404);
    }

    public function testOwnerRemovesAnItem(): void
    {
        [$ownerId, $productId] = $this->buyerWithProduct('eng-feat-wishlist-remove');
        $wishlistId            = EngagementTestDatabase::wishlist($ownerId, 'Removal list');
        EngagementTestDatabase::wishlistItem($wishlistId, $productId);
        $this->loginShieldUserById($ownerId);

        $result = $this->post("wishlists/{$wishlistId}/items/{$productId}/remove", $this->withCsrf([]));

        $result->assertStatus(302);

        $count = db()->table('wishlist_items')
            ->where('wishlist_id', $wishlistId)
            ->where('product_id', $productId)
            ->countAllResults();

        self::assertSame(0, $count);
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
            'username' => 'eng_wisher_' . $suffix,
            'email'    => 'eng_wisher_' . $suffix . '@example.test',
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

    /**
     * Clears the memoized Shield logged-in state + session payload so the
     * next feature request behaves as anonymous (mirror of the internals
     * of Tests\Support\TestCase::loginShieldUser /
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

    private function draftProduct(string $slug): int
    {
        // Own family per product: products.font_family_id is UNIQUE.
        $familyId = \Tests\Support\Catalog\CatalogTestDatabase::family('Engagement Family ' . $slug);

        return \Tests\Support\Catalog\CatalogTestDatabase::product(3, $familyId, $slug, 'draft');
    }
}
