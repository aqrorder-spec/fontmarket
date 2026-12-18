<?php

declare(strict_types=1);

namespace Modules\Catalog\Domain\Enums;

/**
 * Taxonomy kind for the shared taxonomy CRUD commands (CAT-003): categories
 * and tags are both admin-managed lookup tables with identical shape, so a
 * single command pair (CreateTaxonomyValue/UpdateTaxonomyValue) drives both
 * kinds through this discriminator.
 *
 * @covers CAT-003
 */
enum TaxonomyType: string
{
    case CATEGORY = 'category';
    case TAG = 'tag';

    /**
     * @return list<string> all case values (validation surface)
     */
    public static function caseValues(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }

    /** Owning table name for this taxonomy kind. */
    public function tableName(): string
    {
        return $this === self::CATEGORY ? 'categories' : 'tags';
    }

    /** Human label used in audit contexts and error messages. */
    public function label(): string
    {
        return $this === self::CATEGORY ? 'category' : 'tag';
    }
}
