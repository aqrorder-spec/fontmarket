<?php

declare(strict_types=1);

namespace Tests\Feature\Modules\Catalog;

use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Modules\Catalog\Database\Migrations\CreateCatalogTables;
use Modules\Engagement\Database\Migrations\CreateEngagementWishlists;
use Tests\Support\Catalog\CatalogTestDatabase;
use Tests\Support\Engagement\EngagementTestDatabase;
use Tests\Support\TestCase;

/**
 * STOREFRONT FM-ST-07 (P2): the product detail page is the buyer's
 * wishlist entry point.
 *
 * Lanes:
 *   - an authenticated buyer with owned lists sees ONE CSRF-protected
 *     save-to-wishlist form (action /wishlists/items) submitting
 *     identifiers ONLY — hidden product_id + select wishlist_id with the
 *     OWNED lists (a foreign buyer's list never renders in the select);
 *   - a guest (and a list-less buyer) sees the manager LINK, never the
 *     form — guests are predictable: the link and the POST route both
 *     land in the session filter's login redirect;
 *   - a buyer submission through the exact form payload lands the
 *     wishlist_items row with the 'Added to your wishlist.' flash;
 *   - a guest POST never lands a row (the session filter floor);
 *   - a FOREIGN wishlist id (another buyer's list) is refused
 *     server-side — AddItemToWishlist's ownership floor through the new
 *     route, zero rows (IDOR);
 *   - a duplicate pair flashes 'already on this wishlist' and stays ONE
 *     row (the UNIQUE floor semantics);
 *   - a DRAFT product id is refused ('not available for wishlists')
 *     through the frozen Catalog seam — zero rows.
 *
 * Staging mirrors ProductDetailPurchaseTest + the Engagement wishlists
 * migration guard (WishlistFlowTest conventions for the wishlists rows).
 *
 * @covers ENG-005 CAT-007
 */
final class ProductDetailWishlistTest extends TestCase
{
    use FeatureTestTrait;
    use DatabaseTestTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace   = null;

    protected function setUp(): void
    {
        parent::setUp();

        if (! \Tests\Support\Table::exists('users')) {
            CatalogTestDatabase::ensureUsersTable(); // stand-in if discovery did not run
        }
        if (! \Tests\Support\Table::exists('license_templates')) {
            CatalogTestDatabase::ensureLicenseTemplates();
        }
        if (! \Tests\Support\Table::exists('products')) {
            (new CreateCatalogTables())->up();
            CatalogTestDatabase::ensureProductLicenseOptions();
        }
        if (! \Tests\Support\Table::exists('wishlists')) {
            (new CreateEngagementWishlists())->up();
        }

        CatalogTestDatabase::licenseTemplate(21);
    }

    protected function tearDown(): void
    {
        if (\Tests\Support\Table::exists('wishlist_items')) {
            \Tests\Support\Table::clear('wishlist_items');
        }
        if (\Tests\Support\Table::exists('wishlists')) {
            \Tests\Support\Table::clear('wishlists');
        }

        parent::tearDown();
    }

    // ----------------------------------------------------------------
    // The rendered action (FM-ST-07 acceptance)
    // ----------------------------------------------------------------

    public function testBuyerWithOwnedListsSeesTheCsrfProtectedSaveForm(): void
    {
        $userId = $this->loginAs('buyer');

        $productId = $this->stagePublishedProduct('wish-form-a');

        $ownA = EngagementTestDatabase::wishlist($userId, 'Display faces');
        $ownB = EngagementTestDatabase::wishlist($userId, 'Text faces');

        // A FOREIGN buyer's list must NEVER appear in the select (the
        // query is owner-scoped — only the viewer's own lists render).
        $strangerId = $this->stageUser();
        EngagementTestDatabase::wishlist($strangerId, 'Stranger list');

        $result = $this->get('catalog/products/wish-form-a');

        $result->assertOK();

        // ONE form posting identifiers only (hidden product_id + select
        // wishlist_id) to the new Engagement route; the CSRF hidden field
        // rides along (tokenRandomize=false — the session-stable hash).
        $result->assertSeeElement('form[action=/wishlists/items]');
        $result->assertSeeElement('input[name=product_id]');
        $result->assertSeeElement('input[value=' . $productId . ']');
        $result->assertSeeElement('select[name=wishlist_id]');
        $result->assertSeeElement('option[value=' . $ownA . ']');
        $result->assertSeeElement('option[value=' . $ownB . ']');
        $result->assertSeeElement('input[name=' . csrf_token() . ']');
        $result->assertSeeElement('button[type=submit]');

        $body = (string) $result->getBody();

        self::assertMatchesRegularExpression('/form[^>]*method="post"[^>]*action="\/wishlists\/items"/s', $body);

        $result->assertSee('Display faces');
        $result->assertSee('Text faces');

        // The foreign buyer's list name never renders on this surface.
        self::assertStringNotContainsString('Stranger list', $body);
    }

    public function testGuestSeesTheManagerLinkNotTheForm(): void
    {
        $this->stagePublishedProduct('wish-guest-link');

        $result = $this->get('catalog/products/wish-guest-link');

        $result->assertOK();

        // The predictable guest posture: the manager link renders (its
        // target lands in the session filter's login redirect).
        $result->assertSeeElement('a[href=/account/wishlists]');
        $result->assertSee('Save to a wishlist');

        // The form never renders for a guest — no select, no POST target.
        $body = (string) $result->getBody();
        self::assertStringNotContainsString('name="wishlist_id"', $body);
        self::assertStringNotContainsString('action="/wishlists/items"', $body);
    }

    public function testListlessBuyerSeesTheLinkNotTheForm(): void
    {
        $this->loginAs('buyer');

        $this->stagePublishedProduct('wish-empty-lists');

        $result = $this->get('catalog/products/wish-empty-lists');

        $result->assertOK();

        $result->assertSeeElement('a[href=/account/wishlists]');

        $body = (string) $result->getBody();
        self::assertStringNotContainsString('name="wishlist_id"', $body);
        self::assertStringNotContainsString('action="/wishlists/items"', $body);
    }

    // ----------------------------------------------------------------
    // Submission behavior (the unchanged command chain through the new
    // presentation route)
    // ----------------------------------------------------------------

    public function testBuyerSavesTheProductThroughTheDetailForm(): void
    {
        $userId = $this->loginAs('buyer');

        $productId  = $this->stagePublishedProduct('wish-save-a');
        $wishlistId = EngagementTestDatabase::wishlist($userId, 'Save target');

        $result = $this->post('wishlists/items', $this->withCsrf([
            'wishlist_id' => $wishlistId,
            'product_id'  => $productId,
        ]));

        $result->assertRedirect();

        $count = db()->table('wishlist_items')
            ->where('wishlist_id', $wishlistId)
            ->where('product_id', $productId)
            ->countAllResults();

        self::assertSame(1, $count, 'The detail form submission landed the wishlist row.');

        $result->assertSessionHas('message', 'Added to your wishlist.');
    }

    public function testGuestSubmissionIsTheSessionFilterLoginRedirect(): void
    {
        $strangerId = $this->stageUser();
        $productId  = $this->stagePublishedProduct('wish-guest-post');

        $wishlistId = EngagementTestDatabase::wishlist($strangerId, 'Guest target');

        $this->post('wishlists/items', $this->withCsrf([
            'wishlist_id' => $wishlistId,
            'product_id'  => $productId,
        ]))->assertRedirect();

        $count = db()->table('wishlist_items')->countAllResults();

        self::assertSame(0, $count, 'A guest POST never lands a row (the session filter floor).');
    }

    public function testForeignWishlistIsRefusedServerSide(): void
    {
        $ownerId    = $this->stageUser();
        $productId  = $this->stagePublishedProduct('wish-idor-a');
        $wishlistId = EngagementTestDatabase::wishlist($ownerId, 'Foreign list');

        // An authenticated attacker POSTs another buyer's wishlist id.
        $attackerId = $this->loginAs('buyer');

        self::assertNotSame($ownerId, $attackerId);

        $result = $this->post('wishlists/items', $this->withCsrf([
            'wishlist_id' => $wishlistId,
            'product_id'  => $productId,
        ]));

        $result->assertRedirect();
        $result->assertSessionHas('error', 'That wishlist is no longer available.');

        $count = db()->table('wishlist_items')
            ->where('wishlist_id', $wishlistId)
            ->countAllResults();

        self::assertSame(0, $count, 'The mutation is refused server-side (IDOR — ownership floor).');
    }

    public function testDuplicatePairIsRefusedAndStaysOneRow(): void
    {
        $userId = $this->loginAs('buyer');

        $productId  = $this->stagePublishedProduct('wish-dup-a');
        $wishlistId = EngagementTestDatabase::wishlist($userId, 'Dup list');

        $this->post('wishlists/items', $this->withCsrf([
            'wishlist_id' => $wishlistId,
            'product_id'  => $productId,
        ]))->assertRedirect();

        $second = $this->post('wishlists/items', $this->withCsrf([
            'wishlist_id' => $wishlistId,
            'product_id'  => $productId,
        ]));

        $second->assertRedirect();
        $second->assertSessionHas('message', 'That font is already on this wishlist.');

        $count = db()->table('wishlist_items')
            ->where('wishlist_id', $wishlistId)
            ->where('product_id', $productId)
            ->countAllResults();

        self::assertSame(1, $count, 'The duplicate pair stays exactly one row.');
    }

    public function testDraftProductIsRefusedThroughTheDetailRoute(): void
    {
        $userId = $this->loginAs('buyer');

        // Stage a published product (so the detail page exists) plus a
        // DRAFT product whose id is posted directly.
        $this->stagePublishedProduct('wish-draft-anchor');

        $familyId    = CatalogTestDatabase::family('Wish Draft Family');
        $draftProductId = CatalogTestDatabase::product(7, $familyId, 'wish-draft-product', 'draft');

        $wishlistId = EngagementTestDatabase::wishlist($userId, 'Draft target');

        $result = $this->post('wishlists/items', $this->withCsrf([
            'wishlist_id' => $wishlistId,
            'product_id'  => $draftProductId,
        ]));

        $result->assertRedirect();
        $result->assertSessionHas('message', 'That font is not available for wishlists.');

        $count = db()->table('wishlist_items')->where('wishlist_id', $wishlistId)->countAllResults();

        self::assertSame(0, $count, 'A draft product never enters a wishlist (the frozen Catalog seam floor).');
    }

    // ----------------------------------------------------------------
    // Helpers (ProductDetailPurchaseTest + WishlistFlowTest patterns)
    // ----------------------------------------------------------------

    /**
     * CSRF token for POSTing through the global csrf filter
     * (tokenRandomize=false, regenerate=true — hash read fresh per
     * request).
     *
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    private function withCsrf(array $params): array
    {
        $params[csrf_token()] = csrf_hash();

        return $params;
    }

    /**
     * NEEDS_REVIEW (ADR-0014): Shield 1.2 public API — UserModel::save,
     *       User::addGroup, auth()->login. Verify against the installed
     *       vendor at the owner gate; fixes are mechanical and local to
     *       this file (ProductDetailPurchaseTest pattern).
     */
    private function loginAs(string $group): int
    {
        $suffix = bin2hex(random_bytes(4));

        $users = model(\CodeIgniter\Shield\Models\UserModel::class);

        $user = new \CodeIgniter\Shield\Entities\User();
        $user->fill([
            'username' => $group . '_' . $suffix,
            'email'    => $group . '_' . $suffix . '@example.test',
            'password' => 'Secret1234!',
        ]);
        $users->save($user);

        $userId = (int) $users->getInsertID();

        $user = $users->findById($userId);
        $user->addGroup($group);

        $this->loginShieldUser($user);

        return $userId;
    }

    /**
     * Stage a user WITHOUT logging in (the IDOR/guest lanes need the row
     * only — WishlistFlowTest stageUser pattern).
     */
    private function stageUser(): int
    {
        helper('auth');

        $users  = model(\CodeIgniter\Shield\Models\UserModel::class);
        $suffix = bin2hex(random_bytes(4));

        $user = new \CodeIgniter\Shield\Entities\User();
        $user->fill([
            'username' => 'wish_stager_' . $suffix,
            'email'    => 'wish_stager_' . $suffix . '@example.test',
            'password' => 'Secret1234!',
        ]);
        $users->save($user);

        return (int) $users->getInsertID();
    }

    /**
     * Stage one published, priced product with a default active option
     * (unique slug per call; ProductDetailPurchaseTest pattern).
     */
    private function stagePublishedProduct(string $slug): int
    {
        $familyId  = CatalogTestDatabase::family(sprintf('%s Family', $slug));
        $productId = CatalogTestDatabase::product(7, $familyId, $slug, 'published', [
            'price_amount_minor' => 4900,
            'currency'           => 'USD',
        ]);

        CatalogTestDatabase::licenseOption($productId, 21, ['is_default' => 1]);

        return $productId;
    }
}
