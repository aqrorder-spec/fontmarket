<?php

declare(strict_types=1);

namespace Modules\Catalog\Domain\Enums;

/**
 * Provenance of font metadata values (CAT-004 acceptance: metadata may come
 * from validated creator input OR from an analysis process — the source must
 * be recorded). Stored on font_metadata.metadata_source.
 *
 * 'analysis' rows are written by the Asset module's scan/analysis pipeline
 * later (Asset module branch); the Catalog creator path always stores
 * 'creator_input' — it never fabricates analysis provenance.
 *
 * @covers CAT-004
 */
enum MetadataSource: string
{
    case CREATOR_INPUT = 'creator_input';
    case ANALYSIS = 'analysis';

    /**
     * @return list<string> all case values (validation surface)
     */
    public static function caseValues(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }

    public function isAutomated(): bool
    {
        return $this === self::ANALYSIS;
    }
}
