<?php

declare(strict_types=1);

namespace Modules\Engagement\Domain\Enums;

/**
 * Wishlist visibility switch (PRD §6.11 ENG; ADR-0026 §7).
 *
 * PRIVATE is the default: only the owner (and admin surfaces following
 * the existing authorization model) may read. PUBLIC opens the wishlist
 * as a shareable collection readable by anyone, anonymous visitors
 * included — mutations stay owner-only regardless of visibility.
 *
 * @covers ENG-004
 */
enum WishlistVisibility: string
{
    case PRIVATE = 'private';
    case PUBLIC = 'public';

    /** @return list<string> all case values (validation input) */
    public static function caseValues(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }

    /** Anonymous-readable predicate. */
    public function isPubliclyReadable(): bool
    {
        return $this === self::PUBLIC;
    }
}
