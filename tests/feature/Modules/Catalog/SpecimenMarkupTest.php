<?php

declare(strict_types=1);

namespace Tests\Feature\Modules\Catalog;

use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Modules\Catalog\Database\Migrations\CreateCatalogTables;
use Tests\Support\Catalog\CatalogTestDatabase;
use Tests\Support\TestCase;

/**
 * STOREFRONT FM-ST-09 (P2): the specimen preview attribute regression.
 *
 * The re-audit found detail.php emitting data-fm-specimen-preview" —
 * a trailing quote INSIDE the attribute name, so the HTML tokenizer
 * parses the attribute literally as data-fm-specimen-preview" and
 * resources/js/specimen.js's querySelector('[data-fm-specimen-preview]')
 * never resolves the preview node (the JS exits at its !preview guard
 * and NO control ever binds).
 *
 * Lanes (raw-body markup assertions — the Batch B convention):
 *   - the published detail render emits the attribute EXACTLY well
 *     formed (bare name, whitespace-delimited) and the malformed
 *     trailing-quote form can never return;
 *   - the whole specimen.js binding contract renders: the section
 *     root with the §6.12 beacon attrs (data-fm-specimen +
 *     data-product-id/data-endpoint/data-csrf — the best-effort
 *     beacon surface SpecimenInteractionTest owns) plus every control
 *     hook (data-fm-specimen-text/-size/-leading/-align).
 *
 * Browser-level JS execution is an owner-side gate (the re-audit §7
 * limitation) — these lanes lock the server-rendered contract the
 * script binds against.
 *
 * @covers CAT-005
 */
final class SpecimenMarkupTest extends TestCase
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

        CatalogTestDatabase::licenseTemplate(21);
    }

    public function testSpecimenPreviewAttributeIsWellFormed(): void
    {
        $this->stagePublishedProduct('specimen-attr-regression');

        $result = $this->get('catalog/products/specimen-attr-regression');

        $result->assertOK();

        $body = (string) $result->getBody();

        // The well-formed name: whitespace (newline) directly after the
        // attribute token, continuing the tag with data-initial.
        self::assertMatchesRegularExpression(
            '/<div[^>]*data-fm-specimen-preview\s+data-initial=/',
            $body,
            'The specimen preview attribute is the bare, whitespace-delimited name.',
        );

        // The malformed regression: a quote character glued to the END of
        // the attribute name (the tokenizer would absorb it INTO the
        // attribute name and the JS selector would never match).
        self::assertDoesNotMatchRegularExpression(
            '/data-fm-specimen-preview["\']/',
            $body,
            'The malformed trailing-quote attribute form must never return (FM-ST-09).',
        );
    }

    public function testAllSpecimenJsHooksAndBeaconAttributesRender(): void
    {
        $productId = $this->stagePublishedProduct('specimen-hooks-contract');

        $result = $this->get('catalog/products/specimen-hooks-contract');

        $result->assertOK();

        $body = (string) $result->getBody();

        // The section root the script iterates (specimen.js:20), carrying
        // the §6.12 best-effort analytics beacon attrs (lines 109-112).
        self::assertMatchesRegularExpression('/<section[^>]*data-fm-specimen[^>]*data-product-id="/', $body);
        self::assertMatchesRegularExpression('/<section[^>]*data-fm-specimen[^>]*data-endpoint="/', $body);
        self::assertMatchesRegularExpression('/<section[^>]*data-fm-specimen[^>]*data-csrf="/', $body);

        // Every control the script binds (specimen.js:24-27) — raw-body
        // markup assertions: CI4's DOMParser selector grammar is
        // attr=value ONLY (parseSelector explode('=') fatals on a bare
        // attribute name with no value — run 51945703495 diagnosed the
        // 'Undefined array key 1'); the [tag + attr + delimiter] regex
        // pins each bare hook exactly (the -size regex stays distinct
        // from the -size-value span by the <input anchor).
        self::assertMatchesRegularExpression('/<input[^>]*\sdata-fm-specimen-text[\s>]/', $body);
        self::assertMatchesRegularExpression('/<input[^>]*\sdata-fm-specimen-size[\s>]/', $body);
        self::assertMatchesRegularExpression('/<input[^>]*\sdata-fm-specimen-leading[\s>]/', $body);
        self::assertMatchesRegularExpression('/<select[^>]*\sdata-fm-specimen-align[\s>]/', $body);

        // The preview payload carries the family name (data-initial — the
        // JS restore value) and the beacon pins THIS product's id.
        self::assertMatchesRegularExpression('/data-product-id="' . $productId . '"/', $body);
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
