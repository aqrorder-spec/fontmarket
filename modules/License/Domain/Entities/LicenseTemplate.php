<?php

declare(strict_types=1);

namespace Modules\License\Domain\Entities;

use DateTimeImmutable;
use InvalidArgumentException;
use Modules\License\Domain\ValueObjects\UsageLimit;

/**
 * Platform-approved license template (LIC-001): name, description, optional
 * usage-limit dimensions, active flag. No price here — per-product pricing
 * arrives with product_license_options in License part 2 (branch-scoped).
 *
 * Immutable domain object: UpdateTemplate/DeactivateTemplate use cases build
 * modified copies via withDetails()/deactivate() and persist through the
 * repository. Deactivation never deletes the row (records preserved — LIC-005
 * sibling history rule; snapshots/entitlements in part 3 reference templates).
 *
 * Pure PHP (no CI4 dependencies) per ARCHITECTURE.md Domain layering.
 *
 * @covers LIC-001
 */
final class LicenseTemplate
{
    public const NAME_MAX_LENGTH = 191;
    public const SLUG_MAX_LENGTH = 191;
    public const DESCRIPTION_MAX_LENGTH = 2000;

    /** @param list<UsageLimit> $usageLimits at most one per kind */
    private function __construct(
        public readonly ?int $id,
        public readonly string $name,
        public readonly string $slug,
        public readonly string $description,
        public readonly bool $isActive,
        public readonly array $usageLimits,
        public readonly ?DateTimeImmutable $createdAt,
        public readonly ?DateTimeImmutable $updatedAt,
    ) {
        if ($name === '' || strlen($name) > self::NAME_MAX_LENGTH) {
            throw new InvalidArgumentException(
                'Template name must be 1..' . self::NAME_MAX_LENGTH . ' characters.',
            );
        }

        if (
            preg_match('/^[A-Za-z0-9_-]{1,' . self::SLUG_MAX_LENGTH . '}$/', $slug) !== 1
        ) {
            throw new InvalidArgumentException(sprintf('Template slug "%s" is not url-safe.', $slug));
        }

        if (strlen($description) > self::DESCRIPTION_MAX_LENGTH) {
            throw new InvalidArgumentException(
                'Template description must be at most ' . self::DESCRIPTION_MAX_LENGTH . ' characters.',
            );
        }

        $kinds = array_map(static fn (UsageLimit $limit): string => $limit->kind, $usageLimits);

        if (count($kinds) !== count(array_unique($kinds))) {
            throw new InvalidArgumentException('Duplicate usage-limit kinds are not allowed.');
        }
    }

    /**
     * New template state before first persistence (id null, active by default;
     * the admin form may explicitly submit is_active=false).
     *
     * @param list<UsageLimit> $usageLimits
     */
    public static function draft(
        string $name,
        string $slug,
        string $description,
        array $usageLimits,
        bool $isActive = true,
    ): self {
        return new self(null, $name, $slug, $description, $isActive, $usageLimits, null, null);
    }

    /**
     * CI4 4.7 model seam: the DataConverter looks for a static
     * reconstruct() on the configured $returnType class and hands over the
     * casted row. Raw query-builder rows work equally well (values coerced).
     */
    public static function reconstruct(array $row): self
    {
        $limits = [];

        foreach (UsageLimit::LIMIT_COLUMNS as $column) {
            $value = $row[$column] ?? null;
            $limit = UsageLimit::fromColumnValue($column, $value === null ? null : (int) $value);

            if ($limit !== null) {
                $limits[] = $limit;
            }
        }

        return new self(
            isset($row['id']) ? (int) $row['id'] : null,
            (string) ($row['name'] ?? ''),
            (string) ($row['slug'] ?? ''),
            (string) ($row['description'] ?? ''),
            (bool) ($row['is_active'] ?? true),
            $limits,
            self::toDateTime($row['created_at'] ?? null),
            self::toDateTime($row['updated_at'] ?? null),
        );
    }

    /** Alias of reconstruct() for repository/experience symmetry with DTO::fromRow(). */
    public static function fromRow(array $row): self
    {
        return self::reconstruct($row);
    }

    /** Modified copy carrying editable fields (update use case). */
    public function withDetails(
        string $name,
        string $slug,
        string $description,
        array $usageLimits,
    ): self {
        return new self(
            $this->id,
            $name,
            $slug,
            $description,
            $this->isActive,
            $usageLimits,
            $this->createdAt,
            $this->updatedAt,
        );
    }

    /**
     * Modified copy with is_active=false (deactivate use case). There is
     * deliberately no activate() in this branch: re-activation is not part
     * of the LIC-001 surface and stays a recorded decision for later parts.
     */
    public function deactivate(): self
    {
        return new self(
            $this->id,
            $this->name,
            $this->slug,
            $this->description,
            false,
            $this->usageLimits,
            $this->createdAt,
            $this->updatedAt,
        );
    }

    /**
     * Persistable row shape (allowed fields only; id/timestamps are managed
     * by the model). Unset limits are written as NULL so cleared limits stick
     * on updates.
     *
     * @return array<string, string|int|bool|null>
     */
    public function toRow(): array
    {
        $row = [
            'name'        => $this->name,
            'slug'        => $this->slug,
            'description' => $this->description,
            'is_active'   => $this->isActive,
        ];

        foreach (UsageLimit::LIMIT_COLUMNS as $column) {
            $row[$column] = null;
        }

        foreach ($this->usageLimits as $limit) {
            $row[$limit->column()] = $limit->limit;
        }

        return $row;
    }

    public function usageLimitByKind(string $kind): ?UsageLimit
    {
        foreach ($this->usageLimits as $limit) {
            if ($limit->kind === $kind) {
                return $limit;
            }
        }

        return null;
    }

    /** @return list<array{kind: string, limit: int}> */
    public function usageLimitsToArray(): array
    {
        return array_map(static fn (UsageLimit $limit): array => $limit->toArray(), $this->usageLimits);
    }

    private static function toDateTime(mixed $value): ?DateTimeImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }

        return $value instanceof DateTimeImmutable ? $value : new DateTimeImmutable((string) $value);
    }
}
