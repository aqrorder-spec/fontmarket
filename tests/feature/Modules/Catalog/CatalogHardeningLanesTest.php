<?php

declare(strict_types=1);

namespace Tests\Feature\Modules\Catalog;

use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Common\Pagination\PageRequest;
use Modules\Catalog\Config\Services as CatalogServices;
use Tests\Support\Catalog\CatalogTestDatabase;
use Tests\Support\TestCase;
use Tests\Support\Table;

/**
 * PM-RIDER-03 (PM-AUD-03 PM3-CAT-04/06/07, 2027-01-01): Catalog's never-
 * dispositioned mechanical P4s, each pinned by its lane —
 *
 *   CAT-04: the TEXT floors (full_description 16383 = the 65535-byte
 *           TEXT budget ÷ utf8mb4's 4-byte worst case), the metadata
 *           list caps (item ≤ 100, count ≤ 64), the dead update-side
 *           slug rule removed (slug is immutable on update);
 *   CAT-06: the three accepted-but-ignored sort keys honored, the two
 *           unbounded public reads bounded (LIMIT 500);
 *   CAT-07: the public detail row normalized to the entity's typed
 *           shape, FontMetadata's decode gated on is_array.
 *
 * @covers PM3-CAT-04 PM3-CAT-06 PM3-CAT-07
 */
final class CatalogHardeningLanesTest extends TestCase
{
    use FeatureTestTrait;
    use DatabaseTestTrait;

    protected $migrate     = false;
    protected $migrateOnce = false;
    protected $refresh     = false;
    protected $namespace   = null;

    protected function setUp(): void
    {
        parent::setUp();

        if (! Table::exists('products')) {
            CatalogTestDatabase::stage([]);
        }
    }

    protected function tearDown(): void
    {
        Table::truncateMaster();

        parent::tearDown();
    }

    /**
     * PM3-CAT-04: a body over the TEXT byte budget was a raw engine
     * 'Data too long' under strict mode; the validation floor now refuses
     * it at the boundary.
     */
    public function testAnOverlongFullDescriptionIsRefusedByValidation(): void
    {
        $this->loginAs('creator');

        $result = $this->post('creator/products', $this->withCsrf([
            'slug'             => 'text-floor-lane',
            'display_name'     => 'Text Floor Font',
            'family_name'      => 'Text Floor Family',
            'foundry'          => '',
            'short_description' => '',
            'full_description' => str_repeat('x', 16384),
            'design_story'     => '',
            'usage_notes'      => '',
        ]));

        $result->assertStatus(302);

        $errors = session()->getFlashdata('errors') ?? [];

        self::assertArrayHasKey('full_description', $errors, 'PM3-CAT-04: the over-long body is a named validation error.');
        self::assertSame(0, db()->table('products')->where('slug', 'text-floor-lane')->countAllResults(), 'No product row lands for the over-long body.');
    }

    /**
     * PM3-CAT-04: the metadata list cap — 65 items in one field is
     * refused (≤ 64 is the ceiling), never stored verbatim into the JSON
     * column.
     */
    public function testAnOverlongMetadataListIsRefused(): void
    {
        $creatorId = $this->loginAs('creator');
        CatalogTestDatabase::stage([$creatorId]);

        $productId = CatalogTestDatabase::product(
            $creatorId,
            CatalogTestDatabase::family('Metadata Cap Family'),
            'metadata-cap-' . bin2hex(random_bytes(3)),
            'draft',
        );

        $result = $this->post('creator/products/' . $productId . '/metadata', $this->withCsrf([
            'classification'     => 'sans',
            'variable_axes'      => implode(' ', array_map(static fn (int $i): string => 'axis' . $i, range(1, 65))),
            'supported_scripts'  => 'latin',
            'supported_languages' => 'en',
            'opentype_features'  => 'kern',
        ]));

        $result->assertRedirect();

        $errors = session()->getFlashdata('errors') ?? [];

        self::assertNotSame([], $errors, 'PM3-CAT-04: the 65-item list is refused.');
        self::assertSame(0, db()->table('font_metadata')->where('font_family_id', CatalogTestDatabase::family('Metadata Cap Family'))->countAllResults(), 'No metadata row lands for the refused list.');
    }

    /**
     * PM3-CAT-04: the metadata item cap — a 101-character single item is
     * refused (≤ 100 is the ceiling).
     */
    public function testAnOverlongMetadataItemIsRefused(): void
    {
        $creatorId = $this->loginAs('creator');
        CatalogTestDatabase::stage([$creatorId]);

        $productId = CatalogTestDatabase::product(
            $creatorId,
            CatalogTestDatabase::family('Metadata Item Family'),
            'metadata-item-' . bin2hex(random_bytes(3)),
            'draft',
        );

        $result = $this->post('creator/products/' . $productId . '/metadata', $this->withCsrf([
            'classification'     => 'sans',
            'supported_scripts'  => str_repeat('a', 101),
            'supported_languages' => 'en',
            'opentype_features'  => 'kern',
        ]));

        $result->assertRedirect();

        $errors = session()->getFlashdata('errors') ?? [];

        self::assertNotSame([], $errors, 'PM3-CAT-04: the 101-character item is refused.');
    }

    /**
     * PM3-CAT-04: the update path's dead slug rule is gone — posting a
     * slug alongside a name update never renames (the command takes name
     * + is_active only; slug is the immutable public URL key).
     */
    public function testTheTaxonomyUpdateNeverRenamesTheSlug(): void
    {
        $this->loginAs('admin');

        db()->table('categories')->insert([
            'slug'       => 'immutable-slug-lane',
            'name'       => 'Original Name',
            'is_active'  => 1,
            'created_at' => '2027-01-01 10:00:00',
            'updated_at' => '2027-01-01 10:00:00',
        ]);
        $categoryId = (int) db()->insertID();

        $result = $this->post('admin/catalog/taxonomy/categories/' . $categoryId, $this->withCsrf([
            'name'      => 'Renamed Category',
            'slug'      => 'a-rename-never-lands',
            'is_active' => '1',
        ]));

        $result->assertRedirect();

        $row = db()->table('categories')->where('id', $categoryId)->get()->getRowArray();

        self::assertSame('Renamed Category', $row['name'], 'The name update lands.');
        self::assertSame('immutable-slug-lane', $row['slug'], 'PM3-CAT-04: the posted slug never renames — slug is immutable on update.');
    }

    /**
     * PM3-CAT-04 (the dead rule's behavioral half): a name-only update
     * carries no slug field at all — the old shared rule set refused it
     * (a required slug the flow never consumed); the update rule set
     * takes the name alone and the rename lands.
     */
    public function testANameOnlyTaxonomyUpdateLands(): void
    {
        $this->loginAs('admin');

        db()->table('categories')->insert([
            'slug'       => 'name-only-lane',
            'name'       => 'Original Name',
            'is_active'  => 1,
            'created_at' => '2027-01-01 10:00:00',
            'updated_at' => '2027-01-01 10:00:00',
        ]);
        $categoryId = (int) db()->insertID();

        $result = $this->post('admin/catalog/taxonomy/categories/' . $categoryId, $this->withCsrf([
            'name'      => 'Renamed Without Slug',
            'is_active' => '1',
        ]));

        $result->assertRedirect();

        $row = db()->table('categories')->where('id', $categoryId)->get()->getRowArray();

        self::assertSame('Renamed Without Slug', $row['name'], 'PM3-CAT-04: a name-only update lands — the dead required-slug rule is gone.');
        self::assertSame('name-only-lane', $row['slug'], 'The slug never moves.');
    }

    /**
     * PM3-CAT-06: the creator list's 'id' sort key is honored — the
     * staged rows have id order and updated order deliberately opposed.
     */
    public function testTheCreatorListHonorsTheIdSortKey(): void
    {
        $creatorId = 331;
        CatalogTestDatabase::stage([$creatorId]);

        // One family per product (products carries UNIQUE font_family_id).
        $firstId  = CatalogTestDatabase::product($creatorId, CatalogTestDatabase::family('Sort Key Family A'), 'sort-key-a', 'draft');
        $secondId = CatalogTestDatabase::product($creatorId, CatalogTestDatabase::family('Sort Key Family B'), 'sort-key-b', 'draft');

        // Lower id updated LATER — 'updated' (DESC) and 'id' (DESC) now
        // answer opposite orders, so a lane can tell them apart.
        db()->table('products')->where('id', $firstId)->update(['updated_at' => '2027-01-01 12:00:00']);
        db()->table('products')->where('id', $secondId)->update(['updated_at' => '2027-01-01 11:00:00']);

        $byUpdated = CatalogServices::creatorProductsQuery()->listForCreator(
            $creatorId,
            PageRequest::of(1, 10, 'updated'),
        );
        $byId = CatalogServices::creatorProductsQuery()->listForCreator(
            $creatorId,
            PageRequest::of(1, 10, 'id'),
        );

        self::assertSame($firstId, (int) $byUpdated->items[0]->id, "'updated' answers the later-updated row first (the default order).");
        self::assertSame($secondId, (int) $byId->items[0]->id, "PM3-CAT-06: 'id' answers the higher id first — the key is honored, no longer accepted-and-ignored.");
    }

    /**
     * PM3-CAT-06: the moderation queue's allowlisted keys are honored
     * ('updated' keeps the documented oldest-first order).
     */
    public function testTheModerationQueueHonorsTheSortKey(): void
    {
        $creatorId = 332;
        CatalogTestDatabase::stage([$creatorId]);

        // One family per product (products carries UNIQUE font_family_id).
        $firstId  = CatalogTestDatabase::product($creatorId, CatalogTestDatabase::family('Queue Sort Family A'), 'queue-sort-a', 'under_review');
        $secondId = CatalogTestDatabase::product($creatorId, CatalogTestDatabase::family('Queue Sort Family B'), 'queue-sort-b', 'under_review');

        // Higher id updated EARLIER — 'updated' (ASC, oldest first) and
        // 'id' (ASC) answer opposite orders.
        db()->table('products')->where('id', $firstId)->update(['updated_at' => '2027-01-01 12:00:00']);
        db()->table('products')->where('id', $secondId)->update(['updated_at' => '2027-01-01 11:00:00']);

        $queue = fn (string $sort) => array_column(
            CatalogServices::moderationQueueQuery()->listQueue(PageRequest::of(1, 10, $sort))->items,
            'id',
        );

        $byUpdated = array_map(static fn ($id): int => (int) $id, $queue('updated'));
        $byId      = array_map(static fn ($id): int => (int) $id, $queue('id'));

        self::assertSame([$secondId, $firstId], $byUpdated, "'updated' keeps the documented oldest-updated-first queue order.");
        self::assertSame([$firstId, $secondId], $byId, "PM3-CAT-06: 'id' answers the lower id first — the key is honored.");
    }

    /**
     * PM3-CAT-06: the taxonomy list is bounded (LIMIT 500) — 501 active
     * categories answer 500 rows.
     */
    public function testTheTaxonomyListIsBounded(): void
    {
        $rows = [];

        for ($i = 1; $i <= 501; $i++) {
            $rows[] = [
                'slug'       => sprintf('bound-lane-cat-%03d', $i),
                'name'       => sprintf('Bound Lane Category %d', $i),
                'is_active'  => 1,
                'created_at' => '2027-01-01 10:00:00',
                'updated_at' => '2027-01-01 10:00:00',
            ];
        }

        db()->table('categories')->insertBatch($rows);

        $list = \Modules\Catalog\Infrastructure\DatabaseProvider::taxonomyRepository()
            ->list(\Modules\Catalog\Domain\Enums\TaxonomyType::CATEGORY, false);

        self::assertCount(500, $list, 'PM3-CAT-06: the taxonomy read answers at most 500 rows.');
    }

    /**
     * PM3-CAT-06: the collection detail's card list is bounded — 501
     * attached published products answer 500 cards.
     */
    public function testTheCollectionCardsListIsBounded(): void
    {
        $creatorId = 333;
        CatalogTestDatabase::stage([$creatorId]);

        $collectionId = CatalogTestDatabase::collection('cards-bound-lane', 'Cards Bound Lane');

        // One family per product (products carries UNIQUE font_family_id) —
        // the batches are the bound read's own staging, not the helpers.
        $familyRows = [];
        $productRows = [];

        for ($i = 1; $i <= 501; $i++) {
            $familyRows[] = [
                'family_name' => sprintf('Cards Bound Family %d', $i),
                'created_at'  => '2027-01-01 10:00:00',
                'updated_at'  => '2027-01-01 10:00:00',
            ];
            $productRows[] = [
                'creator_id'     => $creatorId,
                'font_family_id' => 0,
                'slug'           => sprintf('cards-bound-%03d', $i),
                'display_name'   => sprintf('Cards Bound %d', $i),
                'status'         => 'published',
                'version'        => 1,
                'created_at'     => '2027-01-01 10:00:00',
                'updated_at'     => '2027-01-01 10:00:00',
            ];
        }

        db()->table('font_families')->insertBatch($familyRows);

        $familyIds = array_column(
            db()->table('font_families')->select('id')->where('family_name LIKE', 'Cards Bound Family %')->orderBy('id', 'ASC')->get()->getResultArray(),
            'id',
        );

        foreach ($productRows as $index => &$row) {
            $row['font_family_id'] = (int) $familyIds[$index];
        }
        unset($row);

        db()->table('products')->insertBatch($productRows);

        $productIds = array_column(
            db()->table('products')->select('id')->where('slug LIKE', 'cards-bound-%')->orderBy('id', 'ASC')->get()->getResultArray(),
            'id',
        );

        $attachRows = array_map(
            static fn (int $productId): array => [
                'collection_id' => $collectionId,
                'product_id'     => $productId,
                'sort_order'    => 0,
                'created_at'     => '2027-01-01 10:00:00',
                'updated_at'     => '2027-01-01 10:00:00',
            ],
            $productIds,
        );

        db()->table('collection_products')->insertBatch($attachRows);

        $cards = \Modules\Catalog\Infrastructure\DatabaseProvider::collectionRepository()
            ->listPublishedProductCards($collectionId);

        self::assertCount(500, $cards, "PM3-CAT-06: the collection detail's card read answers at most 500 rows.");
    }

    /**
     * PM3-CAT-07: the public detail's product row carries the entity's
     * typed scalars (is_int on id/creator_id/version/price) — the same
     * shape the creator surface answers, no driver-string ids.
     */
    public function testThePublicDetailProductRowCarriesEntityTypedScalars(): void
    {
        $creatorId = 334;
        CatalogTestDatabase::stage([$creatorId]);

        $productId = CatalogTestDatabase::product(
            $creatorId,
            CatalogTestDatabase::family('Type Parity Family'),
            'type-parity-lane',
            'published',
            [
                'price_amount_minor' => 4900,
                'currency'           => 'USD',
                'published_at'       => '2027-01-01 10:00:00',
            ],
        );

        $detail = CatalogServices::publicCatalogQuery()->findPublishedBySlug('type-parity-lane');

        self::assertNotNull($detail);

        $product = $detail->product;

        self::assertSame($productId, $product['id'], 'The id is the product id.');
        self::assertIsInt($product['id'], 'PM3-CAT-07: id is an int on the public surface — the creator surface\'s shape.');
        self::assertIsInt($product['creator_id'], 'creator_id is an int.');
        self::assertIsInt($product['version'], 'version is an int.');
        self::assertIsInt($product['price_amount_minor'], 'price_amount_minor is an int.');
        self::assertSame('Type Parity Family', $product['family_name'], 'The joined extras the detail view reads still ride alongside.');
    }

    /**
     * PM3-CAT-07: a scalar JSON column decodes to null through the
     * gate — never leaks the scalar into the list-shaped contract.
     */
    public function testAScalarMetadataJsonColumnDecodesToNull(): void
    {
        $creatorId = 335;
        CatalogTestDatabase::stage([$creatorId]);

        $familyId = CatalogTestDatabase::family('Decode Gate Family');

        CatalogTestDatabase::product($creatorId, $familyId, 'decode-gate-lane', 'published', [
            'published_at' => '2027-01-01 10:00:00',
        ]);
        CatalogTestDatabase::metadata($familyId);

        // A hand-edited scalar in one list-shaped JSON column.
        db()->table('font_metadata')->update(
            ['variable_axes' => '"just-a-string"'],
            ['font_family_id' => $familyId],
        );

        $detail = CatalogServices::publicCatalogQuery()->findPublishedBySlug('decode-gate-lane');

        self::assertNotNull($detail);

        $metadata = $detail->metadata;
        self::assertNull($metadata['variable_axes'], 'PM3-CAT-07: the scalar decode answers null through the is_array gate — never the scalar.');
    }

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

    private function loginAs(string $group): int
    {
        $suffix = bin2hex(random_bytes(4));

        helper('auth');

        $users = model(\CodeIgniter\Shield\Models\UserModel::class);

        $user = new \CodeIgniter\Shield\Entities\User();
        $user->fill([
            'username' => $group . '_' . $suffix,
            'email'    => $group . '_' . $suffix . '@example.test',
            'password' => 'Secret1234!',
        ]);
        $users->save($user);

        $user = $users->findById($users->getInsertID());
        $user->addGroup($group);

        $this->loginShieldUser($user);

        return (int) $user->id;
    }
}
