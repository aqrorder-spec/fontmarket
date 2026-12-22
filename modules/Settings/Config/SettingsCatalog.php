<?php

declare(strict_types=1);

namespace Modules\Settings\Config;

use Modules\Settings\Domain\Entities\SettingDefinition;
use Modules\Settings\Domain\Exceptions\SettingKeyNotFound;

/**
 * Single closed registry of ALL runtime business settings (PRD §13.2 table,
 * REA-MAP §3 module 18): key, type, default, validation metadata and the
 * TBD decision marker for every default. One source feeds the typed
 * SettingsService, the CI4 validation of the admin form and the admin view.
 *
 * SECRETS ARE FORBIDDEN HERE (PRD §13.1 hard rule): API keys, AWS credentials,
 * webhook secrets and tokens live in env only and can NEVER appear as
 * catalog rows. Business values only — every isSecret flag is false.
 *
 * NO OWN MIGRATION: persistence lives in the codeigniter4/settings package
 * table (vendor migration in the vendor namespace, applied at the owner
 * `spark migrate --all` gate — PLAN §3 note 16). When the package is absent
 * (this authoring sandbox) the ArraySettingStore fallback serves tests
 * only and is non-persistent by design.
 *
 * Defaults discipline: every default below carries its TBD marker
 * (DEC-001/006/008/010 + open defaults) — none is a silently final choice.
 */
final class SettingsCatalog
{
    /** codeigniter4/settings context prefix for every qualified key. */
    public const CONTEXT = 'Marketplace';

    /**
     * ISO-4217 allow-list for defaultCurrency — the marketplace supported
     * set (owner decision 2026-12-22: IDR/USD; single closed list in
     * Common\Money\SupportedCurrencies, mirrored here because the catalog
     * is what validates persisted settings). TBD DEC-008 (default).
     */
    public const CURRENCIES = \Common\Money\SupportedCurrencies::ALL;

    /** @var array<string, SettingDefinition>|null memoized PRD §13.2 rows */
    private static ?array $definitions = null;

    /**
     * All PRD §13.2 rows keyed by short key, in table order.
     *
     * @return array<string, SettingDefinition>
     */
    public static function definitions(): array
    {
        if (self::$definitions === null) {
            self::$definitions = [
                'siteName' => new SettingDefinition(
                    key: 'siteName',
                    type: SettingDefinition::TYPE_STRING,
                    default: 'FontMarket',
                    label: 'Site name',
                    description: 'Marketplace display name used in page titles, emails and the storefront header.',
                    maxLength: 191,
                    tbd: 'TBD DEC-001 (default "FontMarket")',
                ),
                'platformFeePercent' => new SettingDefinition(
                    key: 'platformFeePercent',
                    type: SettingDefinition::TYPE_DECIMAL,
                    default: null,
                    label: 'Platform fee percent',
                    description: 'Marketplace commission percent per sale (0..100). Empty means the platform fee is OFF.',
                    min: 0,
                    max: 100,
                    tbd: 'TBD DEC-010 (default null = fee off)',
                ),
                'downloadAttemptLimit' => new SettingDefinition(
                    key: 'downloadAttemptLimit',
                    type: SettingDefinition::TYPE_INT,
                    default: 0,
                    label: 'Download attempt limit',
                    description: 'Maximum download attempts per grant; 0 means uncapped.',
                    min: 0,
                    tbd: 'TBD (0 = uncapped default)',
                ),
                'downloadUrlTtlSeconds' => new SettingDefinition(
                    key: 'downloadUrlTtlSeconds',
                    type: SettingDefinition::TYPE_INT,
                    default: 300,
                    label: 'Download URL TTL (seconds)',
                    description: 'Seconds a signed download URL stays valid (bounds 30..3600).',
                    min: 30,
                    max: 3600,
                    tbd: 'TBD (default 300 seconds)',
                ),
                'activePaymentProviders' => new SettingDefinition(
                    key: 'activePaymentProviders',
                    type: SettingDefinition::TYPE_ARRAY,
                    default: ['fake'],
                    label: 'Active payment providers',
                    description: 'Allow-list of active payment provider ids (comma-separated in the form).',
                    tbd: 'TBD DEC-006 (default ["fake"])',
                ),
                'maintenanceMode' => new SettingDefinition(
                    key: 'maintenanceMode',
                    type: SettingDefinition::TYPE_BOOL,
                    default: false,
                    label: 'Maintenance mode',
                    description: 'When on, the storefront shows the maintenance page instead of shopping routes.',
                    tbd: 'TBD (default off)',
                ),
                'defaultCurrency' => new SettingDefinition(
                    key: 'defaultCurrency',
                    type: SettingDefinition::TYPE_STRING,
                    default: 'USD',
                    label: 'Default currency',
                    description: 'Default ISO-4217 currency for prices and checkout totals.',
                    allowList: self::CURRENCIES,
                    tbd: 'TBD DEC-008 (default USD)',
                ),
            ];
        }

        return self::$definitions;
    }

    /**
     * Short keys in PRD §13.2 table order.
     *
     * @return list<string>
     */
    public static function keys(): array
    {
        return array_keys(self::definitions());
    }

    public static function has(string $key): bool
    {
        return isset(self::definitions()[$key]);
    }

    /**
     * @throws SettingKeyNotFound when the key is not in the catalog
     */
    public static function definition(string $key): SettingDefinition
    {
        $definition = self::definitions()[$key] ?? null;

        if ($definition === null) {
            throw SettingKeyNotFound::forKey($key);
        }

        return $definition;
    }

    /**
     * CI4 validation rules for the admin bulk-update form (labels included,
     * Notification-module style). Shape validation only — numeric BOUNDS
     stay in the SettingsService domain floor, which is authoritative.
     *
     * @return array<string, array{label: string, rules: string}>
     */
    public static function validationRules(): array
    {
        $rules = [
            'siteName'              => ['label' => 'Site name', 'rules' => 'required|max_length[191]'],
            'platformFeePercent'    => ['label' => 'Platform fee percent', 'rules' => 'permit_empty|decimal'],
            'downloadAttemptLimit'  => ['label' => 'Download attempt limit', 'rules' => 'required|is_natural'],
            'downloadUrlTtlSeconds' => ['label' => 'Download URL TTL', 'rules' => 'required|is_natural'],
            'activePaymentProviders' => ['label' => 'Active payment providers', 'rules' => 'required|max_length[255]'],
            'maintenanceMode'       => ['label' => 'Maintenance mode', 'rules' => 'permit_empty|in_list[0,1]'],
            'defaultCurrency'       => [
                'label' => 'Default currency',
                'rules' => 'required|in_list[' . implode(',', self::CURRENCIES) . ']',
            ],
        ];

        return $rules;
    }
}
