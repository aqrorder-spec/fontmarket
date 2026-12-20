<?php

declare(strict_types=1);

namespace Tests\Support\Catalog;

use Modules\License\Application\Contracts\LicenseOptionQueryInterface;
use Modules\License\Application\DTO\LicenseTemplateSummary;

/**
 * Test double for the FROZEN License module seam consumed by Catalog
 * (LicenseOptionQueryInterface — PRD §8.3 read contract): constructible
 * template list with configurable ids/active flags so Catalog tests never
 * depend on the License module's own repositories.
 */
final class StubLicenseOptionQuery implements LicenseOptionQueryInterface
{
    /** @var array<int, LicenseTemplateSummary> */
    private array $templates = [];

    /**
     * @param array<int, array{id?: int, name?: string, slug?: string, is_active?: bool}> $templates
     */
    public function __construct(array $templates = [])
    {
        foreach ($templates as $index => $definition) {
            $id = (int) ($definition['id'] ?? ($index + 1));

            $this->templates[$id] = new LicenseTemplateSummary(
                id: $id,
                name: (string) ($definition['name'] ?? sprintf('License %d', $id)),
                slug: (string) ($definition['slug'] ?? sprintf('license-%d', $id)),
                description: (string) ($definition['description'] ?? 'Stub template'),
                isActive: (bool) ($definition['is_active'] ?? true),
                usageLimits: [],
            );
        }
    }

    public function listActive(): array
    {
        return array_values(array_filter(
            $this->templates,
            static fn (LicenseTemplateSummary $template): bool => $template->isActive,
        ));
    }

    public function find(int $id): ?LicenseTemplateSummary
    {
        return $this->templates[$id] ?? null;
    }

    public function findMany(array $ids): array
    {
        $found = [];

        foreach ($ids as $id) {
            if (isset($this->templates[$id])) {
                $found[$id] = $this->templates[$id];
            }
        }

        return $found;
    }
}
