<?php

declare(strict_types=1);

namespace Modules\Engagement\Domain\Policies;

use Modules\Engagement\Domain\Enums\ReviewStatus;

/**
 * Review domain policy predicates (pure — shared by entities, use cases
 * and queries so the visibility/edit rules can never drift).
 *
 * PRD §6.11: "Tidak boleh menampilkan review yang dihapus/suspended"
 * and pending-moderation reviews are equally non-public (ADR-0026 §5
 * pre-moderation model).
 *
 * @covers ENG-001 ENG-002
 */
final class ReviewPolicy
{
    /**
     * Public listing predicate: approved status AND not soft-deleted.
     * The deleted_at half is checked by the caller (query/repository
     * WHERE clause) — this predicate answers the status half only.
     */
    public static function isPubliclyVisibleStatus(ReviewStatus $status): bool
    {
        return $status->isPubliclyVisible();
    }

    /**
     * Owner-edit window (ADR-0026 §5): only a pending review may be
     * edited — an approved review is a published record, and
     * rejected/suspended reviews are closed moderation evidence.
     */
    public static function isOwnerEditable(ReviewStatus $status): bool
    {
        return $status->isOwnerEditable();
    }
}
