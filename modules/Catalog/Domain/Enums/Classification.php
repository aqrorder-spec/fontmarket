<?php

declare(strict_types=1);

namespace Modules\Catalog\Domain\Enums;

/**
 * Family classification vocabulary (CAT-004; PRD §6.3 "Font metadata":
 * serif/sans/mono/display/script/handwriting/variable/other). Stored on
 * font_metadata.classification as a string-backed enum value.
 *
 * @covers CAT-004
 */
enum Classification: string
{
    case SERIF = 'serif';
    case SANS = 'sans';
    case MONO = 'mono';
    case DISPLAY = 'display';
    case SCRIPT = 'script';
    case HANDWRITING = 'handwriting';
    case VARIABLE = 'variable';
    case OTHER = 'other';

    /**
     * @return list<string> all case values (validation surface)
     */
    public static function caseValues(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }
}
