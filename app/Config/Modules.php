<?php

namespace Config;

use CodeIgniter\Modules\Modules as BaseModules;

/**
 * Modules Configuration (FontMarket).
 *
 * Discovery is ENABLED so vendor packages (Shield, settings, queue, tasks)
 * register their configs/filters via their own Registrar files — the
 * standard CodeIgniter package mechanism.
 *
 * The `routes` discovery alias is intentionally REMOVED: route files are
 * required EXPLICITLY by app/Config/Routes.php (one per module, fixed
 * order — see docs/CONVENTIONS.md). This keeps the route table
 * deterministic while packages still self-register services.
 *
 * NOTE: This class is required prior to Autoloader instantiation,
 *       and does not extend BaseConfig.
 */
class Modules extends BaseModules
{
    /**
     * Enable Auto-Discovery?
     */
    public $enabled = true;

    /**
     * Enable Auto-Discovery Within Composer Packages?
     */
    public $discoverInComposer = true;

    /**
     * The Composer package list for Auto-Discovery.
     *
     * @var array{only?: list<string>, exclude?: list<string>}
     */
    public $composerPackages = [];

    /**
     * Auto-Discovery Rules.
     *
     * 'routes' is deliberately omitted: module routes are wired explicitly
     * through app/Config/Routes.php (PRD §9.4 "Nonaktifkan Auto Routing
     * yang tidak diperlukan dan definisikan route eksplisit").
     * 'filters' is deprecated since 4.4.2 (Registrar covers it).
     *
     * @var list<string>
     */
    public $aliases = [
        'events',
        'registrars',
        'services',
    ];

    /**
     * FontMarket module list (single source for service registration order
     * in Config\Services::registerModules(); routes are aggregated
     * separately by app/Config/Routes.php).
     *
     * @var list<string>
     */
    public $modules = [
        'Identity',
        'Creator',
        'License',
        'Catalog',
        'Asset',
        'Search',
        'Cart',
        'Order',
        'Checkout',
        'Payment',
        'Delivery',
        'Finance',
        'Notification',
        'Analytics',
        'Promotion',
        'Engagement',
        'Admin',
        'Settings',
        'Localization',
        'Tax',
        'Content',
    ];
}
