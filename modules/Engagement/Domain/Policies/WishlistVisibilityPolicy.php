<?php

declare(strict_types=1);

namespace Modules\Engagement\Domain\Policies;

use Modules\Engagement\Domain\Enums\WishlistVisibility;

/**
 * Wishlist read-access policy (PRD §6.11: "Wishlist hanya dapat dibaca
 * pemilik akun kecuali dibuka sebagai public collection"; ADR-0026 §7).
 *
 * The single decision point shared by the Wishlist entity, the query
 * side and the controllers — never re-derived in views, never bypassed
 * by hidden buttons (RBAC-REQ-04 object-level floor).
 *
 * @covers ENG-004
 */
final class WishlistVisibilityPolicy
{
    /**
     * PRIVATE: owner only. PUBLIC: anyone (anonymous included — null
     * viewer). Mutations are always owner-only and are NOT decided here
     * (commands enforce ownership directly).
     */
    public static function canView(WishlistVisibility $visibility, int $ownerId, ?int $viewerId): bool
    {
        if ($visibility->isPubliclyReadable()) {
            return true;
        }

        return $viewerId !== null && $viewerId === $ownerId;
    }
}
