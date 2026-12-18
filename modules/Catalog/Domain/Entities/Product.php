<?php

declare(strict_types=1);

namespace Modules\Catalog\Domain\Entities;

use InvalidArgumentException;
use Modules\Catalog\Domain\Enums\ProductStatus;
use Modules\Catalog\Domain\ValueObjects\ProductSlug;

/**
 * Font family product aggregate root (CAT-001..009; PRD §6.3: the main
 * product model is the Font Family Product — one product page per family,
 * files are styles inside it).
 *
 * The product is the commercial + governance half of the aggregate; the
 * font_families row (identity: family_name, foundry) is the font half and
 * is joined 1:1 through font_family_id. All state changes run through
 * domain use cases which validate actor, current state, and reason
 * (PRD §6.3 note) — withStatus() is only reached after TransitionGuard
 * approval.
 *
 * Pure PHP (no CI4 dependencies) per ARCHITECTURE.md Domain layering.
 *
 * @covers CAT-001 CAT-006 CAT-007 CAT-008
 */
final class Product
{
    public const NAME_MAX_LENGTH = 191;
    public const SHORT_DESCRIPTION_MAX_LENGTH = 255;

    private function __construct(
        public readonly ?int $id,
        public readonly int $creatorId,
        public readonly int $fontFamilyId,
        public readonly ProductSlug $slug,
        public readonly string $displayName,
        public readonly ?string $shortDescription,
        public readonly ?string $fullDescription,
        public readonly ?string $designStory,
        public readonly ?string $usageNotes,
        public readonly ?int $priceMinor,
        public readonly ?string $currency,
        public readonly ProductStatus $status,
        public readonly int $version,
        public readonly ?string $publishedAt,
        public readonly ?string $archivedAt,
        public readonly ?string $createdAt,
        public readonly ?string $updatedAt,
    ) {
        if ($displayName === '' || strlen($displayName) > self::NAME_MAX_LENGTH) {
            throw new InvalidArgumentException(
                'Display name must be 1..' . self::NAME_MAX_LENGTH . ' characters.',
            );
        }

        if ($shortDescription !== null && strlen($shortDescription) > self::SHORT_DESCRIPTION_MAX_LENGTH) {
            throw new InvalidArgumentException(
                'Short description must be at most ' . self::SHORT_DESCRIPTION_MAX_LENGTH . ' characters.',
            );
        }

        // CAT-006: price is integer minor units + ISO currency; the pair is
        // either fully set or fully unset (unset = not configured yet).
        if (($priceMinor === null) !== ($currency === null)) {
            throw new InvalidArgumentException('Price minor units and currency must be set together.');
        }

        if ($priceMinor !== null && $priceMinor < 0) {
            throw new InvalidArgumentException('Price minor units must be non-negative.');
        }

        if ($currency !== null && preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid ISO-4217 currency "%s".', $currency));
        }

        if ($version < 1) {
            throw new InvalidArgumentException('Product version must start at 1.');
        }
    }

    /**
     * @param array<string, mixed> $input editable identity/description fields
     *
     * @phpstan-param array{
     *     displayName: string, shortDescription?: string|null,
     *     fullDescription?: string|null, designStory?: string|null, usageNotes?: string|null
     * } $input
     */
    public static function draft(
        int $creatorId,
        int $fontFamilyId,
        string $slug,
        string $displayName,
        ?string $shortDescription = null,
        ?string $fullDescription = null,
        ?string $designStory = null,
        ?string $usageNotes = null,
    ): self {
        return new self(
            id: null,
            creatorId: $creatorId,
            fontFamilyId: $fontFamilyId,
            slug: ProductSlug::fromString($slug),
            displayName: $displayName,
            shortDescription: $shortDescription,
            fullDescription: $fullDescription,
            designStory: $designStory,
            usageNotes: $usageNotes,
            priceMinor: null,
            currency: null,
            status: ProductStatus::DRAFT,
            version: 1,
            publishedAt: null,
            archivedAt: null,
            createdAt: null,
            updatedAt: null,
        );
    }

    /**
     * Named constructor from a repository row (CONVENTIONS: ::fromRow).
     * Values coerced so raw SQLite/MySQLi rows work alike.
     *
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: isset($row['id']) ? (int) $row['id'] : null,
            creatorId: (int) ($row['creator_id'] ?? 0),
            fontFamilyId: (int) ($row['font_family_id'] ?? 0),
            slug: ProductSlug::fromString((string) ($row['slug'] ?? '')),
            displayName: (string) ($row['display_name'] ?? ''),
            shortDescription: isset($row['short_description']) && $row['short_description'] !== null ? (string) $row['short_description'] : null,
            fullDescription: isset($row['full_description']) && $row['full_description'] !== null ? (string) $row['full_description'] : null,
            designStory: isset($row['design_story']) && $row['design_story'] !== null ? (string) $row['design_story'] : null,
            usageNotes: isset($row['usage_notes']) && $row['usage_notes'] !== null ? (string) $row['usage_notes'] : null,
            priceMinor: isset($row['price_amount_minor']) && $row['price_amount_minor'] !== null ? (int) $row['price_amount_minor'] : null,
            currency: isset($row['currency']) && $row['currency'] !== null ? (string) $row['currency'] : null,
            status: ProductStatus::from((string) ($row['status'] ?? ProductStatus::DRAFT->value)),
            version: (int) ($row['version'] ?? 1),
            publishedAt: isset($row['published_at']) && $row['published_at'] !== null ? (string) $row['published_at'] : null,
            archivedAt: isset($row['archived_at']) && $row['archived_at'] !== null ? (string) $row['archived_at'] : null,
            createdAt: isset($row['created_at']) && $row['created_at'] !== null ? (string) $row['created_at'] : null,
            updatedAt: isset($row['updated_at']) && $row['updated_at'] !== null ? (string) $row['updated_at'] : null,
        );
    }

    /**
     * Static hydration seam for CI4 DataConverter (model $returnType binding).
     *
     * @param array<string, mixed> $row
     */
    public static function reconstruct(array $row): self
    {
        return self::fromRow($row);
    }

    /**
     * Immutable state change through a validated transition. The caller (use
     * case) runs TransitionGuard BEFORE this method (PRD §6.3 note).
     * $publishedAt/$archivedAt are set by the use case on the corresponding
     * transitions (governance timestamps, PRD §6.3 attribute list).
     */
    public function withStatus(
        ProductStatus $to,
        ?string $publishedAt = null,
        ?string $archivedAt = null,
    ): self {
        return new self(
            id: $this->id,
            creatorId: $this->creatorId,
            fontFamilyId: $this->fontFamilyId,
            slug: $this->slug,
            displayName: $this->displayName,
            shortDescription: $this->shortDescription,
            fullDescription: $this->fullDescription,
            designStory: $this->designStory,
            usageNotes: $this->usageNotes,
            priceMinor: $this->priceMinor,
            currency: $this->currency,
            status: $to,
            version: $this->version,
            publishedAt: $publishedAt ?? $this->publishedAt,
            archivedAt: $archivedAt ?? $this->archivedAt,
            createdAt: $this->createdAt,
            updatedAt: $this->updatedAt,
        );
    }

    /**
     * Immutable copy carrying editable identity/description fields (CAT-001
     * draft CRUD; the use case gates on isEditable() first).
     */
    public function withDetails(
        string $displayName,
        ?string $shortDescription,
        ?string $fullDescription,
        ?string $designStory,
        ?string $usageNotes,
    ): self {
        return new self(
            id: $this->id,
            creatorId: $this->creatorId,
            fontFamilyId: $this->fontFamilyId,
            slug: $this->slug,
            displayName: $displayName,
            shortDescription: $shortDescription,
            fullDescription: $fullDescription,
            designStory: $designStory,
            usageNotes: $usageNotes,
            priceMinor: $this->priceMinor,
            currency: $this->currency,
            status: $this->status,
            version: $this->version,
            publishedAt: $this->publishedAt,
            archivedAt: $this->archivedAt,
            createdAt: $this->createdAt,
            updatedAt: $this->updatedAt,
        );
    }

    /**
     * Immutable copy carrying the configured price (CAT-006: integer minor
     * units + currency persisted; the checkout-time snapshot discipline
     * belongs to the Cart/Checkout/Order modules).
     */
    public function withPricing(?int $priceMinor, ?string $currency): self
    {
        if ($priceMinor !== null && $priceMinor < 0) {
            throw new InvalidArgumentException('Price minor units must be non-negative.');
        }

        return new self(
            id: $this->id,
            creatorId: $this->creatorId,
            fontFamilyId: $this->fontFamilyId,
            slug: $this->slug,
            displayName: $this->displayName,
            shortDescription: $this->shortDescription,
            fullDescription: $this->fullDescription,
            designStory: $this->designStory,
            usageNotes: $this->usageNotes,
            priceMinor: $priceMinor,
            currency: $currency,
            status: $this->status,
            version: $this->version,
            publishedAt: $this->publishedAt,
            archivedAt: $this->archivedAt,
            createdAt: $this->createdAt,
            updatedAt: $this->updatedAt,
        );
    }

    /**
     * Immutable copy with a bumped aggregate version (CAT-008: every
     * persisted product change produces a new version + snapshot row).
     */
    public function withNextVersion(): self
    {
        return new self(
            id: $this->id,
            creatorId: $this->creatorId,
            fontFamilyId: $this->fontFamilyId,
            slug: $this->slug,
            displayName: $this->displayName,
            shortDescription: $this->shortDescription,
            fullDescription: $this->fullDescription,
            designStory: $this->designStory,
            usageNotes: $this->usageNotes,
            priceMinor: $this->priceMinor,
            currency: $this->currency,
            status: $this->status,
            version: $this->version + 1,
            publishedAt: $this->publishedAt,
            archivedAt: $this->archivedAt,
            createdAt: $this->createdAt,
            updatedAt: $this->updatedAt,
        );
    }

    /**
     * Persistable row shape (allowed fields only; id, creator_id,
     * font_family_id and timestamps are managed by the model/repository).
     *
     * @return array<string, string|int|null>
     */
    public function toRow(): array
    {
        return [
            'slug'              => $this->slug->value,
            'display_name'      => $this->displayName,
            'short_description' => $this->shortDescription,
            'full_description'  => $this->fullDescription,
            'design_story'      => $this->designStory,
            'usage_notes'       => $this->usageNotes,
            'price_amount_minor' => $this->priceMinor,
            'currency'          => $this->currency,
            'status'            => $this->status->value,
            'version'           => $this->version,
            'published_at'      => $this->publishedAt,
            'archived_at'       => $this->archivedAt,
        ];
    }

    public function statusValue(): string
    {
        return $this->status->value;
    }

    public function slugValue(): string
    {
        return $this->slug->value;
    }

    public function isPubliclyVisible(): bool
    {
        return $this->status->isPubliclyVisible();
    }

    public function isEditable(): bool
    {
        return $this->status->isEditable();
    }

    /**
     * @return array<string, mixed> ViewModel-safe payload (no secrets on this entity)
     */
    public function toArray(): array
    {
        return [
            'id'                => $this->id,
            'creator_id'        => $this->creatorId,
            'font_family_id'   => $this->fontFamilyId,
            'slug'              => $this->slug->value,
            'display_name'      => $this->displayName,
            'short_description' => $this->shortDescription,
            'full_description'  => $this->fullDescription,
            'design_story'      => $this->designStory,
            'usage_notes'       => $this->usageNotes,
            'price_amount_minor' => $this->priceMinor,
            'currency'          => $this->currency,
            'status'            => $this->status->value,
            'version'           => $this->version,
            'published_at'      => $this->publishedAt,
            'archived_at'       => $this->archivedAt,
            'created_at'        => $this->createdAt,
            'updated_at'        => $this->updatedAt,
        ];
    }
}
