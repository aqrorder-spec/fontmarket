<?php

declare(strict_types=1);

namespace Modules\License\Application;

use Common\Authorization\Permissions;
use Common\Persistence\UniqueKeyViolation;
use Common\Tx\AtomicTransaction;
use CodeIgniter\Database\Exceptions\DatabaseException;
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
 * PM2-LIC-03 (2026-12-28): the racing duplicate translation — the update
 * dying raw on the name/slug UNIQUEs (the thrown DatabaseException shape)
 * or surfacing as the repository's silent-posture failure guard is
 * TRANSLATED into the typed TemplateNameTaken after the anchor re-read
 * verifies (fail-closed on an unverified signal).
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

        // PM5-REM-02 (PM-AUD-05 PM5-ADM-01): the update and its audit row
        // share ONE AtomicTransaction boundary — a failing audit write
        // rolls the update back.
        AtomicTransaction::run(
            'license.update_template#' . $id,
            function () use ($updated, $id): void {
                // PM2-LIC-03: the raced duplicate translation — both CI4
                // shapes, each VERIFIED by the anchor re-read (ignoring OUR
                // row) before answering typed; every other failure
                // rethrows unchanged.
                try {
                    $this->templates->update($updated);
                } catch (DatabaseException $collision) {
                    if (UniqueKeyViolation::onTable($collision, 'license_templates')) {
                        $this->assertAnchorsStillFree($updated, $id);
                    }

                    throw $collision;
                } catch (\RuntimeException $guard) {
                    // The default production/child posture: the silent update
                    // failure surfacing as the repository's guard — no driver
                    // classification exists there, the anchor re-read is the
                    // only discriminator (fail-closed on a miss).
                    $this->assertAnchorsStillFree($updated, $id);

                    throw $guard;
                }

                service('auditWriter')->record(
                    'license.template_updated',
                    'license_template',
                    $id,
                    ['name' => $updated->name, 'slug' => $updated->slug],
                );
            },
        );
    }

    /**
     * The anchor re-read AFTER the catch (our row excluded): a taken
     * anchor answers the typed TemplateNameTaken; a free anchor is an
     * unverified signal — the caller rethrows the original failure.
     */
    private function assertAnchorsStillFree(\Modules\License\Domain\Entities\LicenseTemplate $template, int $id): void
    {
        if ($this->templates->nameExists($template->name, $id)) {
            throw TemplateNameTaken::forName($template->name);
        }

        if ($this->templates->slugExists($template->slug, $id)) {
            throw TemplateNameTaken::forSlug($template->slug);
        }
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
