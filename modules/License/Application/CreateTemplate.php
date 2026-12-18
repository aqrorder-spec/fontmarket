<?php

declare(strict_types=1);

namespace Modules\License\Application;

use Common\Authorization\Permissions;
use Modules\License\Domain\Contracts\LicenseTemplateRepositoryInterface;
use Modules\License\Domain\Entities\LicenseTemplate;
use Modules\License\Domain\Exceptions\TemplateNameTaken;
use Modules\License\Domain\ValueObjects\UsageLimit;

/**
 * Create a platform-approved license template (LIC-001).
 *
 * Authorization at the use-case boundary (PRD §27.5 rule 5; RBAC-REQ-03),
 * persistence through the repository contract, audit through the shared
 * AuditWriter seam (ADR-0012).
 *
 * @covers LIC-001
 */
final class CreateTemplate
{
    public function __construct(private readonly LicenseTemplateRepositoryInterface $templates)
    {
    }

    /**
     * @param array{
     *     name: string,
     *     slug: string,
     *     description?: string,
     *     is_active?: bool,
     *     usageLimits?: array<string, int|null>
     * } $input keyed by usage-limit kind; null/absent kind = limit not set
     *     (TBD semantics, PRD §6.7 + DEC-013).
     *
     * @throws \Common\Authorization\AuthorizationDeniedException
     * @throws \InvalidArgumentException                  invalid name/slug/limits
     * @throws TemplateNameTaken                           name or slug duplicate
     *
     * @return int created template id
     */
    public function handle(array $input): int
    {
        // permission binding decision: ADMIN_SETTINGS_MANAGE (no dedicated license key in matrix)
        service('authorizer')->requirePermission(Permissions::ADMIN_SETTINGS_MANAGE);

        $template = LicenseTemplate::draft(
            name: (string) ($input['name'] ?? ''),
            slug: (string) ($input['slug'] ?? ''),
            description: (string) ($input['description'] ?? ''),
            usageLimits: self::normalizeLimits($input['usageLimits'] ?? []),
            isActive: filter_var($input['is_active'] ?? true, FILTER_VALIDATE_BOOL),
        );

        if ($this->templates->nameExists($template->name)) {
            throw TemplateNameTaken::forName($template->name);
        }

        if ($this->templates->slugExists($template->slug)) {
            throw TemplateNameTaken::forSlug($template->slug);
        }

        $id = $this->templates->insert($template);

        service('auditWriter')->record(
            'license.template_created',
            'license_template',
            $id,
            ['name' => $template->name, 'slug' => $template->slug],
        );

        return $id;
    }

    /**
     * Map raw kind => value input to VOs; empty/absent values drop out as
     * unset limits.
     *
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
