<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Catalog;

use Modules\Catalog\Domain\Entities\FontMetadata;
use Modules\Catalog\Domain\Enums\Classification;
use Modules\Catalog\Domain\Enums\MetadataSource;
use Tests\Support\TestCase;

/**
 * Glyph/language metadata provenance (CAT-004, SHOULD: metadata can come
 * from validated creator input OR an analysis process — the source is
 * recorded). Covers the vocabulary enums and the entity's source stamping;
 * the JSON shape validation itself lives in SaveFontMetadata (feature lane
 * through Tests\Feature\Modules\Catalog).
 *
 * @covers CAT-004
 */
final class FontMetadataSourceTest extends TestCase
{
    public function testMetadataSourceVocabularyIsExactlyTwoValues(): void
    {
        self::assertSame(['creator_input', 'analysis'], MetadataSource::caseValues());
        self::assertTrue(MetadataSource::ANALYSIS->isAutomated());
        self::assertFalse(MetadataSource::CREATOR_INPUT->isAutomated());
    }

    public function testClassificationVocabularyMatchesPrdList(): void
    {
        // PRD §6.3: serif/sans/mono/display/script/handwriting/variable/other.
        self::assertSame(
            ['serif', 'sans', 'mono', 'display', 'script', 'handwriting', 'variable', 'other'],
            Classification::caseValues(),
        );
    }

    public function testCreatorPathStampsCreatorInputSource(): void
    {
        $metadata = FontMetadata::draft(
            fontFamilyId: 1,
            classification: 'sans',
            variableAxes: '["wght", "wdth"]',
            supportedScripts: '["latin"]',
            supportedLanguages: '["en", "id"]',
            glyphCoverage: '{"latin-basic": 1}',
            opentypeFeatures: '["liga", "kern"]',
            source: MetadataSource::CREATOR_INPUT,
        );

        self::assertSame(MetadataSource::CREATOR_INPUT, $metadata->metadataSource);
        self::assertSame(Classification::SANS, $metadata->classification);

        // Decoded ViewModel payload keeps the recorded source alongside values.
        $payload = $metadata->toArray();

        self::assertSame('creator_input', $payload['metadata_source']);
        self::assertSame(['wght', 'wdth'], $payload['variable_axes']);
        self::assertSame(['en', 'id'], $payload['supported_languages']);
        self::assertSame(['liga', 'kern'], $payload['opentype_features']);
        self::assertSame(['latin'], $payload['supported_scripts']);
    }

    public function testAnalysisSourceRoundTripsFromRow(): void
    {
        // The Asset module pipeline later writes analysis rows; rows keep
        // their source through repository reads.
        $metadata = FontMetadata::fromRow([
            'font_family_id'     => 2,
            'classification'     => 'display',
            'variable_axes'      => null,
            'supported_scripts'  => '["latin"]',
            'supported_languages' => null,
            'glyph_coverage'     => null,
            'opentype_features'  => null,
            'metadata_source'    => 'analysis',
        ]);

        self::assertSame(MetadataSource::ANALYSIS, $metadata->metadataSource);
        self::assertSame(Classification::DISPLAY, $metadata->classification);
    }

    public function testUnknownClassificationIsRejected(): void
    {
        $this->expectException(\ValueError::class);
        FontMetadata::draft(1, 'grotesque');
    }
}
