<?php

declare(strict_types=1);

namespace Tests\Feature\Modules\Catalog;

use CodeIgniter\Test\DatabaseTestTrait;
use Common\Authorization\ActorContext;
use Common\Authorization\AuthorizationDeniedException;
use Common\Authorization\Permissions;
use Modules\Catalog\Application\Commands\CreateTaxonomyValue;
use Modules\Catalog\Application\Commands\UpdateTaxonomyValue;
use Modules\Catalog\Domain\Enums\TaxonomyType;
use Modules\Catalog\Domain\Exceptions\InvalidTaxonomyValue;
use Modules\Catalog\Domain\Exceptions\TaxonomyValueNotFound;
use Tests\Support\Catalog\CatalogCommandsFactory;
use Tests\Support\Catalog\CatalogTestDatabase;
use Tests\Support\Catalog\SpyAuditWriter;
use Tests\Support\TestCase;

/**
 * Taxonomy admin authorization (CAT-003): taxonomy CRUD is gated by
 * CATALOG_TAXONOMY_MANAGE (moderator/admin per docs/permission-matrix.md).
 * Creators and buyers are denied; the permission holder creates/updates
 * values; assignment validation (active-only) is covered by the
 * integration lane (TaxonomyRepositoryTest).
 *
 * @covers CAT-003
 */
final class TaxonomyAdminAuthzTest extends TestCase
{
    use DatabaseTestTrait;

    /**
     * @var list<string>|string
     */
    protected $namespace = 'Modules\Catalog';

    private const ADMIN     = 2;
    private const CREATOR   = 7;
    private const BUYER     = 9;

    private SpyAuditWriter $audit;

    protected function setUp(): void
    {
        parent::setUp();

        CatalogTestDatabase::stage([self::ADMIN, self::CREATOR, self::BUYER]);

        $this->audit = new SpyAuditWriter();
    }

    public function testTaxonomyManagerMayCreateCategoriesAndTags(): void
    {
        $categoryId = $this->create()->handle($this->taxonomyManager(), TaxonomyType::CATEGORY, 'Serif', 'authz-serif');
        $tagId      = $this->create()->handle($this->taxonomyManager(), TaxonomyType::TAG, 'Retro', 'authz-retro');

        self::assertGreaterThan(0, $categoryId);
        self::assertGreaterThan(0, $tagId);

        self::assertContains('catalog.taxonomy_created', $this->audit->actions());

        $categoryRow = db()->table('categories')->where('slug', 'authz-serif')->get()->getRowArray();
        $tagRow      = db()->table('tags')->where('slug', 'authz-retro')->get()->getRowArray();

        self::assertNotNull($categoryRow);
        self::assertNotNull($tagRow);
        self::assertSame('1', (string) $categoryRow['is_active']);
    }

    public function testCreatorCannotManageTaxonomy(): void
    {
        $this->expectException(AuthorizationDeniedException::class);

        $this->create()->handle($this->creator(), TaxonomyType::CATEGORY, 'Creator Serif', 'authz-creator-serif');
    }

    public function testBuyerCannotManageTaxonomy(): void
    {
        $this->expectException(AuthorizationDeniedException::class);

        $this->create()->handle($this->buyer(), TaxonomyType::TAG, 'Buyer Tag', 'authz-buyer-tag');
    }

    public function testGuestsAreDenied(): void
    {
        $this->expectException(AuthorizationDeniedException::class);

        $this->create()->handle(
            $this->actorContext(null, [], []),
            TaxonomyType::CATEGORY,
            'Guest Serif',
            'authz-guest-serif',
        );
    }

    public function testDuplicateSlugPerKindIsRejected(): void
    {
        $this->create()->handle($this->taxonomyManager(), TaxonomyType::CATEGORY, 'First', 'authz-dup');

        $this->expectException(InvalidTaxonomyValue::class);

        $this->create()->handle($this->taxonomyManager(), TaxonomyType::CATEGORY, 'Second', 'authz-dup');
    }

    public function testSlugMayRepeatAcrossKinds(): void
    {
        $this->create()->handle($this->taxonomyManager(), TaxonomyType::CATEGORY, 'Shared', 'authz-shared');
        $tagId = $this->create()->handle($this->taxonomyManager(), TaxonomyType::TAG, 'Shared', 'authz-shared');

        self::assertGreaterThan(0, $tagId, 'Categories and tags are independent slug namespaces.');
    }

    public function testUpdateTogglesActiveAndKeepsTheRow(): void
    {
        $categoryId = $this->create()->handle($this->taxonomyManager(), TaxonomyType::CATEGORY, 'Toggle', 'authz-toggle');

        $this->update()->handle($this->taxonomyManager(), TaxonomyType::CATEGORY, $categoryId, 'Toggled', false);

        $row = db()->table('categories')->where('id', $categoryId)->get()->getRowArray();

        self::assertSame('Toggled', (string) $row['name']);
        self::assertSame('0', (string) $row['is_active'], 'Deactivation keeps the row (records preserved).');
        self::assertContains('catalog.taxonomy_updated', $this->audit->actions());
    }

    public function testUpdateUnknownValueIsNotFound(): void
    {
        $this->expectException(TaxonomyValueNotFound::class);

        $this->update()->handle($this->taxonomyManager(), TaxonomyType::TAG, 424242, 'Ghost', true);
    }

    public function testUpdateIsDeniedWithoutThePermission(): void
    {
        $categoryId = $this->create()->handle($this->taxonomyManager(), TaxonomyType::CATEGORY, 'Denied', 'authz-denied');

        $this->expectException(AuthorizationDeniedException::class);

        $this->update()->handle($this->creator(), TaxonomyType::CATEGORY, $categoryId, 'Hijacked', true);
    }

    private function create(): CreateTaxonomyValue
    {
        return CatalogCommandsFactory::createTaxonomyValue($this->audit);
    }

    private function update(): UpdateTaxonomyValue
    {
        return CatalogCommandsFactory::updateTaxonomyValue($this->audit);
    }

    private function taxonomyManager(): ActorContext
    {
        return $this->actorContext(self::ADMIN, ['moderator'], [Permissions::CATALOG_TAXONOMY_MANAGE]);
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
