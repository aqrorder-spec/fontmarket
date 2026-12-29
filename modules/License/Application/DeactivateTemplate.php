<?php

declare(strict_types=1);

namespace Modules\License\Application;

use Common\Authorization\Permissions;
use Common\Tx\AtomicTransaction;
use Modules\License\Domain\Contracts\LicenseTemplateRepositoryInterface;
use Modules\License\Domain\Exceptions\TemplateNotFound;

/**
 * Deactivate a platform-approved license template (LIC-001).
 *
 * Idempotent: deactivating an already-inactive template is a silent no-op
 * (safe double-submit, no audit noise — audit records the actual state
 * transition only). Rows are NEVER deleted: templates are platform config
 * with cross-module references ahead (license snapshots in part 3 capture
 * terms; LIC-005 sibling history rule: records preserved).
 *
 * No TransitionGuard domain: is_active is a single boolean flag, not a
 * multi-state machine (PRD §6.3 defines no template lifecycle).
 *
 * @covers LIC-001
 */
final class DeactivateTemplate
{
    public function __construct(private readonly LicenseTemplateRepositoryInterface $templates)
    {
    }

    /**
     * @throws \Common\Authorization\AuthorizationDeniedException
     * @throws TemplateNotFound unknown template id
     */
    public function handle(int $id): void
    {
        // permission binding decision: ADMIN_SETTINGS_MANAGE (no dedicated license key in matrix)
        service('authorizer')->requirePermission(Permissions::ADMIN_SETTINGS_MANAGE);

        $template = $this->templates->findById($id) ?? throw TemplateNotFound::forId($id);

        if (! $template->isActive) {
            return;
        }

        // PM5-REM-02 (PM-AUD-05 PM5-ADM-01): the deactivation and its
        // audit row share ONE AtomicTransaction boundary — a failing
        // audit write rolls the flag back.
        AtomicTransaction::run(
            'license.deactivate_template#' . $id,
            function () use ($template, $id): void {
                $this->templates->update($template->deactivate());

                service('auditWriter')->record(
                    'license.template_deactivated',
                    'license_template',
                    $id,
                    ['name' => $template->name],
                );
            },
        );
    }
}
