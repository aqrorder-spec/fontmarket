<?php

declare(strict_types=1);

namespace Modules\License\Application;

use Common\Authorization\Permissions;
use Modules\License\Domain\Contracts\LicenseTemplateRepositoryInterface;
use Modules\License\Domain\Exceptions\TemplateNameTaken;
use Modules\License\Domain\Exceptions\TemplateNotFound;
use Modules\License\Domain\ValueObjects\UsageLimit;

/**
 * Edit a platform-approved license template (LIC-001): name, slug,
 * description and usage-limit dimensions. is_active is deliberately NOT
 * editable here — the only lifecycle mutation in this branch is the audited,
 * idempotent DeactivateTemplate flow.
 *
 * @covers LIC-001
 */
final class UpdateTemplate
{
    public function __construct(private readonly LicenseTemplateRepositoryInterface $templates)
    {
    }

    /**
     * @param array{
     *     name: string,
     *     slug: string,
     *     description?: string,
     *     usageLimits?: array<string, int|null>
     * } $input
     *
     * @throws \Common\Authorization\AuthorizationDeniedException
     * @throws \InvalidArgumentException invalid values
     * @throws TemplateNotFound           unknown template id
     * @throws TemplateNameTaken          name or slug duplicate (other row)
     */
    public function handle(int $id, array $input): void
    {
        // permission binding decision: ADMIN_SETTINGS_MANAGE (no dedicated license key in matrix)
        service('authorizer')->requirePermission(Permissions::ADMIN_SETTINGS_MANAGE);

        $template = $this->templates->findById($id) ?? throw TemplateNotFound::forId($id);

        $updated = $template->withDetails(
            name: (string) ($input['name'] ?? ''),
            slug: (string) ($input['slug'] ?? ''),
            description: (string) ($input['description'] ?? ''),
            usageLimits: self::normalizeLimits($input['usageLimits'] ?? []),
        );

        if ($this->templates->nameExists($updated->name, $id)) {
            throw TemplateNameTaken::forName($updated->name);
        }

        if ($this->templates->slugExists($updated->slug, $id)) {
            throw TemplateNameTaken::forSlug($updated->slug);
        }

        $this->templates->update($updated);

        service('auditWriter')->record(
            'license.template_updated',
            'license_template',
            $id,
            ['name' => $updated->name, 'slug' => $updated->slug],
        );
    }

    /**
     * @param array<string, int|string|null> $limits
     *
     * @return list<UsageLimit>
     */
    private static function normalizeLimits(array $limits): array
    {
        $normalized = [];

        foreach ($limits as $kind => $value) {
            if ($value === null || $value === '') {
                continue;
            }

            $normalized[] = UsageLimit::fromKind((string) $kind, (int) $value);
        }

        return $normalized;
    }
}
