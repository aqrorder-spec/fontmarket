<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Catalog;

use CodeIgniter\Test\DatabaseTestTrait;
use Modules\Catalog\Infrastructure\Repositories\FontStyleRepository;
use Tests\Support\Catalog\CatalogTestDatabase;
use Tests\Support\TestCase;

/**
 * Font style repository ordering (CAT-002: styles connected to the family
 * with an adjustable display order — listByFamily returns sort_order ASC
 * with a deterministic id tie-breaker).
 *
 * @covers CAT-002
 */
final class FontStyleRepositoryTest extends TestCase
{
    use DatabaseTestTrait;

    /**
     * @var list<string>|string
     */
    protected $namespace = 'Modules\Catalog';

    private FontStyleRepository $styles;

    protected function setUp(): void
    {
        parent::setUp();

        CatalogTestDatabase::stage([7]);

        $this->styles = new FontStyleRepository(
            new \Modules\Catalog\Infrastructure\Models\FontStylesModel(),
        );
    }

    public function testStylesAreListedByDisplayOrder(): void
    {
        $familyId = CatalogTestDatabase::family('Ordering Family');

        // Deliberately inserted out of order.
        CatalogTestDatabase::style($familyId, 'Bold', 3);
        CatalogTestDatabase::style($familyId, 'Regular', 1);
        CatalogTestDatabase::style($familyId, 'Italic', 2);

        $names = array_map(
            static fn ($style): string => $style->name,
            $this->styles->listByFamily($familyId),
        );

        self::assertSame(['Regular', 'Italic', 'Bold'], $names, 'Display order must follow sort_order (CAT-002).');
    }

    public function testSortOrderTieBreaksById(): void
    {
        $familyId = CatalogTestDatabase::family('Tiebreak Family');

        $first  = CatalogTestDatabase::style($familyId, 'Aa', 5);
        $second = CatalogTestDatabase::style($familyId, 'Bb', 5);

        $ids = array_map(
            static fn ($style): int => (int) $style->id,
            $this->styles->listByFamily($familyId),
        );

        self::assertSame([$first, $second], $ids, 'Equal sort_order falls back to insertion id order.');
    }

    public function testMaxSortOrderAndAppend(): void
    {
        $familyId = CatalogTestDatabase::family('Max Sort Family');

        self::assertSame(0, $this->styles->maxSortOrder($familyId));

        CatalogTestDatabase::style($familyId, 'Regular', 1);
        CatalogTestDatabase::style($familyId, 'Bold', 2);

        self::assertSame(2, $this->styles->maxSortOrder($familyId));
    }

    public function testUpdateSortOrderRewritesPosition(): void
    {
        $familyId = CatalogTestDatabase::family('Reorder Family');

        $regular = CatalogTestDatabase::style($familyId, 'Regular', 1);
        $bold    = CatalogTestDatabase::style($familyId, 'Bold', 2);

        $this->styles->updateSortOrder($regular, 2);
        $this->styles->updateSortOrder($bold, 1);

        $names = array_map(
            static fn ($style): string => $style->name,
            $this->styles->listByFamily($familyId),
        );

        self::assertSame(['Bold', 'Regular'], $names);
    }

    public function testRemoveDeletesOnlyTheTargetStyle(): void
    {
        $familyId = CatalogTestDatabase::family('Remove Family');

        $regular = CatalogTestDatabase::style($familyId, 'Regular', 1);
        $bold    = CatalogTestDatabase::style($familyId, 'Bold', 2);

        $this->styles->remove($regular);

        $remaining = $this->styles->listByFamily($familyId);

        self::assertCount(1, $remaining);
        self::assertSame('Bold', $remaining[0]->name);

        $row = db()->table('font_styles')->select('id')->where('id', $bold)->limit(1)->get()->getRowArray();

        self::assertNotNull($row, 'Other styles must be untouched.');
    }

    public function testStylesAreScopedToTheirFamily(): void
    {
        $first  = CatalogTestDatabase::family('Scoped One');
        $second = CatalogTestDatabase::family('Scoped Two');

        CatalogTestDatabase::style($first, 'Only One', 1);

        $otherStyles = $this->styles->listByFamily($second);

        self::assertSame([], $otherStyles, 'A family never sees another family\'s styles.');
    }
}
