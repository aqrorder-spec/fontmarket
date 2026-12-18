<?php

declare(strict_types=1);

namespace Modules\Settings\Application\Queries;

use Modules\Settings\Application\Contracts\SettingsAdminQueryInterface;
use Modules\Settings\Application\Contracts\SettingsServiceInterface;
use Modules\Settings\Config\SettingsCatalog;
use Modules\Settings\Domain\Entities\SettingDefinition;

/**
 * Read model for the admin settings form: current typed values + catalog
 * definitions flattened into ViewModel rows (PRD §27.6 explicit view-data
 * contract; the view does no permission math, no service calls).
 *
 * The CALLER gates ADMIN_SETTINGS_MANAGE (controller boundary) — this query
 * is a pure projection.
 */
final class SettingsAdminQuery implements SettingsAdminQueryInterface
{
    public function __construct(private readonly SettingsServiceInterface $settings)
    {
    }

    /**
     * Row shape per catalog key:
     *   key            short key (form field name)
     *   qualified_key  'Marketplace.<key>' (display/audit reference)
     *   label, description, type, tbd, is_bool
     *   value          typed current value (bool/array/scalar)
     *   form_value     string representation for inputs ('' when null)
     *   options        ?list<string> for select inputs (allow-list)
     *   min, max       ?int numeric bounds (HTML + documentation)
     *
     * @return list<array<string, mixed>>
     */
    public function all(): array
    {
        $rows = [];

        foreach (SettingsCatalog::keys() as $key) {
            $definition = SettingsCatalog::definition($key);
            $rows[]     = $this->rowFor($definition);
        }

        return $rows;
    }

    /**
     * @return array<string, mixed>
     */
    private function rowFor(SettingDefinition $definition): array
    {
        $value = $this->settings->typedCurrent($definition->key);

        return [
            'key'           => $definition->key,
            'qualified_key' => $definition->qualifiedKey(),
            'label'         => $definition->label,
            'description'   => $definition->description,
            'type'          => $definition->type,
            'tbd'           => $definition->tbd,
            'is_bool'       => $definition->type === SettingDefinition::TYPE_BOOL,
            'value'         => $value,
            'form_value'    => $this->formValue($definition, $value),
            'options'       => $definition->allowList(),
            'min'           => $definition->min,
            'max'           => $definition->max,
        ];
    }

    /**
     * String form representation (checkboxes use '1'/'0'; arrays comma-joined).
     */
    private function formValue(SettingDefinition $definition, mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        return match ($definition->type) {
            SettingDefinition::TYPE_BOOL => $value ? '1' : '0',
            SettingDefinition::TYPE_ARRAY => implode(',', (array) $value),
            default => (string) $value,
        };
    }
}
