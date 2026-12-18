<?php

declare(strict_types=1);

namespace Modules\License\Application\DTO;

use Modules\License\Domain\Entities\LicenseTemplate;
use Modules\License\Domain\ValueObjects\UsageLimit;

/**
 * Readonly summary of a platform-approved license template, carried across
 * the LicenseOptionQueryInterface seam (LIC-001; consumed by Catalog part 2
 * when product_license options are configured, and by this module's admin
 * views via ViewModel arrays).
 *
 * @covers LIC-001
 */
final class LicenseTemplateSummary
{
    /**
     * @param list<UsageLimit> $usageLimits set limits only (unset = TBD, DEC-013)
     */
    public function __construct(
        public readonly int $id,
        public readonly string $name,
        public readonly string $slug,
        public readonly string $description,
        public readonly bool $isActive,
        public readonly array $usageLimits,
    ) {
    }

    /**
     * Row shape: one of
     *  - a raw repository projection row (id, name, slug, description,
     *    <usage>_limit..., is_active);
     *  - an entity toArray() payload.
     * Values are coerced so raw SQLite/MySQLi rows work alike.
     */
    public static function fromRow(array $row): self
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
            (int) ($row['id'] ?? 0),
            (string) ($row['name'] ?? ''),
            (string) ($row['slug'] ?? ''),
            (string) ($row['description'] ?? ''),
            (bool) ($row['is_active'] ?? true),
            $limits,
        );
    }

    public static function fromTemplate(LicenseTemplate $template): self
    {
        return new self(
            (int) ($template->id ?? 0),
            $template->name,
            $template->slug,
            $template->description,
            $template->isActive,
            $template->usageLimits,
        );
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

    /**
     * ViewModel-friendly payload (lists only set limits; unset limits are
     * intentionally omitted — DEC-013: unset means TBD, not zero).
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id'           => $this->id,
            'name'         => $this->name,
            'slug'         => $this->slug,
            'description'  => $this->description,
            'is_active'    => $this->isActive,
            'usage_limits' => array_map(
                static fn (UsageLimit $limit): array => $limit->toArray(),
                $this->usageLimits,
            ),
        ];
    }
}
