<?php

declare(strict_types=1);

namespace Modules\Settings\Application\Contracts;

/**
 * Read model feeding the admin settings form (current typed values +
 * SettingsCatalog definitions rendered as form rows).
 *
 * Authorization: the CALLER gates \Common\Authorization\Permissions::
 * ADMIN_SETTINGS_MANAGE before calling all() — this query is a pure read
 * model and performs no permission math itself (PRD §27.5 rule 5).
 */
interface SettingsAdminQueryInterface
{
    /**
     * One row per PRD §13.2 catalog key, in table order, for the admin form.
     *
     * @return list<array<string, mixed>> rows (see SettingsAdminQuery for shape)
     */
    public function all(): array;
}
