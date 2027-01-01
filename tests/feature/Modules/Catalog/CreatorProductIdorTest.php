<?php

declare(strict_types=1);

namespace Tests\Feature\Modules\Catalog;

use CodeIgniter\Test\DatabaseTestTrait;
use Common\Authorization\ActorContext;
use Common\Authorization\AuthorizationDeniedException;
use Common\Authorization\Permissions;
use Modules\Catalog\Domain\Exceptions\ProductNotFound;
use Tests\Support\Catalog\CatalogCommandsFactory;
use Tests\Support\Catalog\CatalogTestDatabase;
use Tests\Support\Catalog\SpyAuditWriter;
use Tests\Support\Catalog\SpyOutbox;
use Tests\Support\Catalog\StubLicenseOptionQuery;
use Tests\Support\TestCase;

/**
 * CRT-004 sibling isolation for the catalog surface (CAT-001): creator A
 * may never mutate creator B's product — every write use case re-verifies
 * CATALOG_PRODUCTS_MANAGE + ownership of the product (IDOR), and denied
 * writes leave the owner's data untouched.
 *
 * @covers CAT-001
 */
final class CreatorProductIdorTest extends TestCase
{
    use DatabaseTestTrait;

    /**
     * @var list<string>|string
     */
    protected $namespace = 'Modules\Catalog';

    private const OWNER    = 7;
    private const INTRUDER = 9;

    private int $productId;

    private SpyAuditWriter $audit;
    private SpyOutbox $outbox;

    protected function setUp(): void
    {
        parent::setUp();

        CatalogTestDatabase::stage([self::OWNER, self::INTRUDER]);

        $familyId = CatalogTestDatabase::family('Idor Family');

        $this->productId = CatalogTestDatabase::product(self::OWNER, $familyId, 'idor-owned', 'draft');

        $this->audit = new SpyAuditWriter();
        $this->outbox = new SpyOutbox();
    }

    public function testIntruderCannotUpdateOwnerProduct(): void
    {
        $this->expectException(AuthorizationDeniedException::class);

        CatalogCommandsFactory::updateProduct($this->audit)->handle(
            $this->intruder(),
            $this->productId,
            ['displayName' => 'Stolen Name', 'familyName' => 'Stolen Family'],
        );
    }

    public function testDeniedUpdateLeavesOwnerRowUntouched(): void
    {
        $before = $this->ownerRow();

        try {
            CatalogCommandsFactory::updateProduct($this->audit)->handle(
                $this->intruder(),
                $this->productId,
                ['displayName' => 'Stolen Name', 'familyName' => 'Stolen Family'],
            );
            $this->fail('AuthorizationDeniedException was expected.');
        } catch (AuthorizationDeniedException) {
            // expected negative-authorization path
        }

        self::assertSame($before, $this->ownerRow(), 'Cross-creator write must not touch the owner row.');
    }

    public function testIntruderCannotSubmitOwnerProduct(): void
    {
        $this->expectException(AuthorizationDeniedException::class);

        CatalogCommandsFactory::submitProductForReview(new \Tests\Support\Catalog\SpyOutbox(), $this->audit)->handle(
            $this->intruder(),
            $this->productId,
        );
    }

    public function testIntruderCannotAddStyleToOwnerProduct(): void
    {
        $this->expectException(AuthorizationDeniedException::class);

        CatalogCommandsFactory::addFontStyle($this->audit)->handle(
            $this->intruder(),
            $this->productId,
            ['name' => 'Stolen Bold'],
        );
    }

    public function testIntruderCannotSetPricingOnOwnerProduct(): void
    {
        $this->expectException(AuthorizationDeniedException::class);

        CatalogCommandsFactory::setProductPricing(new StubLicenseOptionQuery(), $this->audit)->handle(
            $this->intruder(),
            $this->productId,
            ['priceMinor' => 100, 'currency' => 'USD'],
            [],
        );
    }

    public function testIntruderCannotArchiveOwnerProduct(): void
    {
        $this->expectException(AuthorizationDeniedException::class);

        CatalogCommandsFactory::archiveProduct($this->outbox, $this->audit)->handle(
            $this->intruder(),
            $this->productId,
        );
    }

    public function testBuyerWithoutManagePermissionIsDenied(): void
    {
        $this->expectException(AuthorizationDeniedException::class);

        CatalogCommandsFactory::updateProduct($this->audit)->handle(
            $this->buyer(),
            $this->productId,
            ['displayName' => 'Buyer Name', 'familyName' => 'Idor Family'],
        );
    }

    public function testOwnerEditsOwnProduct(): void
    {
        $updated = CatalogCommandsFactory::updateProduct($this->audit)->handle(
            $this->owner(),
            $this->productId,
            ['displayName' => 'Owner Renamed', 'familyName' => 'Idor Family Renamed'],
        );

        self::assertSame('Owner Renamed', $updated->displayName);

        $row = $this->ownerRow();

        self::assertSame('Owner Renamed', (string) $row['display_name']);
    }

    public function testUnknownProductIsNotFound(): void
    {
        $this->expectException(ProductNotFound::class);

        CatalogCommandsFactory::updateProduct($this->audit)->handle(
            $this->owner(),
            424242,
            ['displayName' => 'Ghost', 'familyName' => 'Ghost Family'],
        );
    }

    /**
     * @return array<string, string>
     */
    private function ownerRow(): array
    {
        return db()->table('products')
            ->select('creator_id, slug, display_name, status, version')
            ->where('id', $this->productId)
            ->limit(1)
            ->get()
            ->getRowArray();
    }

    private function owner(): ActorContext
    {
        return $this->actorContext(self::OWNER, ['creator'], [Permissions::CATALOG_PRODUCTS_MANAGE]);
    }

    private function intruder(): ActorContext
    {
        return $this->actorContext(self::INTRUDER, ['creator'], [Permissions::CATALOG_PRODUCTS_MANAGE]);
    }

    private function buyer(): ActorContext
    {
        return $this->actorContext(11, ['buyer'], [Permissions::CATALOG_PUBLIC_READ]);
    }
}
