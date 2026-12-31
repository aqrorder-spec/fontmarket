<?php

declare(strict_types=1);

namespace Modules\Settings\Domain\OperatingMode;

use Common\Marketplace\OperatingMode;

/**
 * THE code-defined marketplace capability registry (the SSOT §4.1 —
 * version-controlled code, never the database). The SSOT's own rule: "This
 * is an example, not a complete registry. The implementation agent must
 * inventory actual modules/use cases before finalizing keys" — every key
 * below maps to a module surface that EXISTS in this repository today;
 * keys for absent surfaces are not invented.
 *
 * Inventing a key here is a scope decision; disabling behavior is not —
 * the registry mirrors what the platform already does.
 *
 * @covers MOM-01
 */
final class MarketplaceCapabilityRegistry
{
    /** The registry schema version (config snapshots pin it; §4.1). */
    public const REGISTRY_VERSION = '1.0';

    /**
     * The code-defined registry. Keys inventory the ACTUAL module surfaces:
     * Creator (applications/stores/payouts), Catalog (creator submission +
     * moderation), Finance (commission rules, payout requests), Payment/
     * Order (refund mechanics).
     */
    private const DEFINITIONS = [
        'seller_management' => [
            'domain' => 'Creator',
            'allowed_modes' => ['MULTI_VENDOR'],
            'default_by_mode' => ['MULTI_VENDOR' => true],
            'requires' => [],
            'risk' => 'high',
            'disable_strategy' => 'block_if_active_sellers',
            'permissions' => ['creator.self.read'],
        ],
        'seller_onboarding' => [
            'domain' => 'Creator',
            'allowed_modes' => ['MULTI_VENDOR'],
            'default_by_mode' => ['MULTI_VENDOR' => true],
            'requires' => ['seller_management'],
            'risk' => 'high',
            'disable_strategy' => 'block_if_pending_applications',
            'permissions' => ['creator.applications.decide'],
        ],
        'seller_product_submission' => [
            'domain' => 'Catalog',
            'allowed_modes' => ['MULTI_VENDOR'],
            'default_by_mode' => ['MULTI_VENDOR' => true],
            'requires' => ['seller_management'],
            'risk' => 'high',
            'disable_strategy' => 'block_if_active_products',
            'permissions' => ['catalog.products.manage'],
        ],
        'seller_product_approval' => [
            'domain' => 'Catalog',
            'allowed_modes' => ['MULTI_VENDOR'],
            'default_by_mode' => ['MULTI_VENDOR' => true],
            'requires' => ['seller_product_submission'],
            'risk' => 'high',
            'disable_strategy' => 'block_if_pending_submissions',
            'permissions' => ['catalog.products.moderate'],
        ],
        'commission_management' => [
            'domain' => 'Finance',
            'allowed_modes' => ['MULTI_VENDOR'],
            'default_by_mode' => ['MULTI_VENDOR' => true],
            'requires' => ['seller_management'],
            'risk' => 'critical',
            'disable_strategy' => 'block_if_open_financial_obligations',
            'permissions' => ['finance.rules.manage'],
        ],
        'seller_payout' => [
            'domain' => 'Finance',
            'allowed_modes' => ['MULTI_VENDOR'],
            'default_by_mode' => ['MULTI_VENDOR' => true],
            'requires' => ['seller_management', 'commission_management'],
            'risk' => 'critical',
            'disable_strategy' => 'block_if_unsettled_balance_or_payout',
            'permissions' => ['finance.payouts.manage'],
        ],
        'refund_management' => [
            'domain' => 'Checkout',
            'allowed_modes' => ['SINGLE_VENDOR', 'MULTI_VENDOR'],
            'default_by_mode' => ['SINGLE_VENDOR' => true, 'MULTI_VENDOR' => true],
            'requires' => [],
            'risk' => 'critical',
            'disable_strategy' => 'requires_maintenance_workflow',
            'permissions' => ['refund.manage'],
        ],
    ];

    /** @var array<string, MarketplaceCapability> */
    private static ?array $parsed = null;

    /**
     * @return array<string, MarketplaceCapability>
     */
    public static function all(): array
    {
        if (self::$parsed === null) {
            self::$parsed = [];

            foreach (self::DEFINITIONS as $key => $definition) {
                self::$parsed[$key] = MarketplaceCapability::fromDefinition($key, $definition);
            }
        }

        return self::$parsed;
    }

    public static function has(string $key): bool
    {
        return isset(self::DEFINITIONS[$key]);
    }

    public static function get(string $key): MarketplaceCapability
    {
        return self::all()[$key] ?? throw UnknownCapability::forKey($key);
    }

    /**
     * The dependency-graph validation (the SSOT §4.1 "prerequisite
     * validators"): every `requires` references a registered key, is
     * allowed in every mode its dependent is allowed in, and the graph is
     * acyclic. Throws on any violation — a broken registry fails closed at
     * load time, never at runtime.
     */
    public static function validateGraph(): void
    {
        self::validateEntries(self::all());
    }

    /**
     * The same validation over an arbitrary entry map — the test seam for
     * mutated registries (a cycle or an unknown requirement must throw,
     * never silently load).
     *
     * @param array<string, MarketplaceCapability> $capabilities
     */
    public static function validateEntries(array $capabilities): void
    {
        foreach ($capabilities as $capability) {
            foreach ($capability->requires as $required) {
                if (! isset($capabilities[$required])) {
                    throw InvalidCapabilityDefinition::unknownRequirement($capability->key, $required);
                }

                $requirement = $capabilities[$required];

                foreach ($capability->allowedModes as $mode) {
                    if (! $requirement->allowsMode($mode)) {
                        throw InvalidCapabilityDefinition::modeForbiddenRequirement(
                            $capability->key,
                            $required,
                            $mode,
                        );
                    }
                }
            }

            if (! $capability->defaultsCoverAllowedModes()) {
                throw InvalidCapabilityDefinition::incompleteDefaults($capability->key);
            }
        }

        self::assertAcyclicEntries($capabilities);
    }

    /**
     * The effective default for a capability under a mode — the registry
     * floor an approved override may only turn OFF (never on against the
     * mode, the SSOT §4.2).
     */
    public static function defaultFor(string $key, OperatingMode $mode): bool
    {
        return self::get($key)->defaultFor($mode);
    }

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::DEFINITIONS);
    }

    /**
     * @param array<string, MarketplaceCapability> $capabilities
     */
    private static function assertAcyclicEntries(array $capabilities): void
    {
        $visiting = [];
        $done = [];

        $visit = static function (string $key, array $stack) use (&$visiting, &$done, &$visit, $capabilities): void {
            if (isset($done[$key])) {
                return;
            }

            if (isset($visiting[$key])) {
                throw InvalidCapabilityDefinition::circularDependency(array_merge($stack, [$key]));
            }

            $visiting[$key] = true;

            foreach ($capabilities[$key]->requires as $required) {
                $visit($required, array_merge($stack, [$key]));
            }

            unset($visiting[$key]);
            $done[$key] = true;
        };

        foreach (array_keys($capabilities) as $key) {
            $visit($key, []);
        }
    }
}
