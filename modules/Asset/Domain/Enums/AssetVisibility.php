<?php

declare(strict_types=1);

namespace Modules\Asset\Domain\Enums;

/**
 * Asset visibility classes (PRD §6.8 "Pemisahan asset"): the four object
 * classes with separate storage roots and access rules.
 *
 *   public            — cover, preview image, gallery, marketing assets
 *   private-master    — paid font files, source bundles, readmes, license
 *                       attachments, buyer download files (STR-001: private
 *                       storage, never public)
 *   quarantine-staging — new objects that have not passed inspection yet
 *                       (pre-ready upload versions live here)
 *   derived           — thumbnails, specimen renderings, preview subsets, or
 *                       other derivatives with their own access rules
 *
 * Each case maps to an adapter path root (StorageAdapterInterface keys are
 * "<root>/<opaque-id>.<ext>"); `private-master`, `quarantine-staging`, and
 * `derived` roots are never publicly served (STR-001; font preview safety,
 * PRD §6.8: a full master font is never exposed as a public preview).
 *
 * NOTE: an `assets` row stores the FINAL class (public/private-master/derived
 * only — an asset is never created with quarantine-staging, that root is
 * exclusively the transient pre-ready window of an upload version).
 *
 * @covers STR-001 STR-002
 */
enum AssetVisibility: string
{
    /** Publicly reachable marketing/preview class. */
    case PUBLIC = 'public';

    /** Private master class (paid fonts, source bundles, buyer downloads). */
    case PRIVATE_MASTER = 'private-master';

    /** Transient class for objects not yet through inspection. */
    case QUARANTINE_STAGING = 'quarantine-staging';

    /** Derived objects (thumbnails, subsets) with their own access rules. */
    case DERIVED = 'derived';

    /** Storage path root segment (object key prefix, snake-free kebab). */
    public function pathRoot(): string
    {
        return $this->value;
    }

    /** True when this class may be referenced by a final (ready) asset row. */
    public function isFinalClass(): bool
    {
        return $this !== self::QUARANTINE_STAGING;
    }

    /**
     * @return list<string> All case values (validation allowlist input).
     */
    public static function caseValues(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }

    /**
     * Final classes only — the allowed intended-class set for a new upload
     * (quarantine-staging is system-internal, never creator-chosen).
     *
     * @return list<string>
     */
    public static function finalClassValues(): array
    {
        return [
            self::PUBLIC->value,
            self::PRIVATE_MASTER->value,
            self::DERIVED->value,
        ];
    }
}
