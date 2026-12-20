<?php

declare(strict_types=1);

namespace Tests\Support\Checkout;

use Modules\License\Application\Contracts\LicenseOptionQueryInterface;
use Modules\License\Application\DTO\LicenseTemplateSummary;
use Modules\License\Domain\ValueObjects\UsageLimit;

/**
 * Test double for the FROZEN License module seam consumed by Checkout
 * (LicenseOptionQueryInterface — PRD §8.3 read contract): a scripted
 * template map; find() returns the template regardless of its active
 * flag (the real seam's find() has no activity filter), listActive()
 * filters.
 */
final class StubLicenseOptionQuery implements LicenseOptionQueryInterface
{
    /** @param array<int, LicenseTemplateSummary> $templatesById keyed by template id */
    public function __construct(private readonly array $templatesById = [])
    {
    }

    public function listActive(): array
    {
        return array_values(array_filter(
            $this->templatesById,
            static fn (LicenseTemplateSummary $template): bool => $template->isActive,
        ));
    }

    public function find(int $id): ?LicenseTemplateSummary
    {
        return $this->templatesById[$id] ?? null;
    }

    public function findMany(array $ids): array
    {
        $found = [];

        foreach ($ids as $id) {
            if (isset($this->templatesById[$id])) {
                $found[$id] = $this->templatesById[$id];
            }
        }

        return $found;
    }

    /**
     * Convenience fixture builder for one template summary with the
     * usage limits the license snapshot composes.
     *
     * @param array{name?: string, description?: string, isActive?: bool, usageLimits?: list<UsageLimit>} $definition
     */
    public static function template(array $definition = []): LicenseTemplateSummary
    {
        return new LicenseTemplateSummary(
            (int) ($definition['id'] ?? 0),
            $definition['name'] ?? 'Desktop License',
            $definition['slug'] ?? 'desktop-license',
            $definition['description'] ?? 'Install on up to the allowed number of desktops.',
            (bool) ($definition['isActive'] ?? true),
            $definition['usageLimits'] ?? [
                UsageLimit::fromKind('desktop', 5),
            ],
        );
    }
}
