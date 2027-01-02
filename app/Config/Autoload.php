<?php

namespace Config;

use CodeIgniter\Config\AutoloadConfig;

/**
 * -------------------------------------------------------------------
 * AUTOLOADER CONFIGURATION
 * -------------------------------------------------------------------
 *
 * FontMarket maps two extra namespaces beyond the stock appstarter:
 *   Common   -> app/Common  (shared kernel: authorization, money, events, ...)
 *   Modules  -> modules/    (PRD §9.1 modular monolith module roots)
 *
 * Paths are expressed relative to this file so constant load-order
 * can never affect resolution.
 */
class Autoload extends AutoloadConfig
{
    /**
     * @var array<string, list<string>|string>
     */
    public $psr4 = [
        APP_NAMESPACE => APPPATH,
        'Common'      => __DIR__ . '/../Common',
        'Modules'     => __DIR__ . '/../../modules',

        // Per-module prefixes (PRD §9.1 module roots). Required for
        // `spark migrate --all` discovery: MigrationRunner iterates the
        // autoloader namespace prefixes and scans each prefix path for
        // Database/Migrations — the umbrella 'Modules' prefix alone would
        // only ever scan modules/Database/Migrations, which does not exist.
        'Modules\\Identity\\'      => __DIR__ . '/../../modules/Identity',
        'Modules\\Creator\\'       => __DIR__ . '/../../modules/Creator',
        'Modules\\License\\'       => __DIR__ . '/../../modules/License',
        'Modules\\Catalog\\'        => __DIR__ . '/../../modules/Catalog',
        'Modules\\Asset\\'          => __DIR__ . '/../../modules/Asset',
        'Modules\\Search\\'         => __DIR__ . '/../../modules/Search',
        'Modules\\Cart\\'           => __DIR__ . '/../../modules/Cart',
        'Modules\\Order\\'          => __DIR__ . '/../../modules/Order',
        'Modules\\Checkout\\'       => __DIR__ . '/../../modules/Checkout',
        'Modules\\Payment\\'        => __DIR__ . '/../../modules/Payment',
        'Modules\\Delivery\\'       => __DIR__ . '/../../modules/Delivery',
        'Modules\\Finance\\'        => __DIR__ . '/../../modules/Finance',
        'Modules\\Notification\\'   => __DIR__ . '/../../modules/Notification',
        'Modules\\Analytics\\'       => __DIR__ . '/../../modules/Analytics',
        'Modules\\Promotion\\'       => __DIR__ . '/../../modules/Promotion',
        'Modules\\Engagement\\'      => __DIR__ . '/../../modules/Engagement',
        'Modules\\Admin\\'          => __DIR__ . '/../../modules/Admin',
        'Modules\\Settings\\'       => __DIR__ . '/../../modules/Settings',
        'Modules\\Localization\\'   => __DIR__ . '/../../modules/Localization',
        'Modules\\Tax\\'           => __DIR__ . '/../../modules/Tax',
        'Modules\\Content\\'        => __DIR__ . '/../../modules/Content',
    ];

    /**
     * @var array<string, string>
     */
    public $classmap = [];

    /**
     * Non-class files always loaded.
     *
     * @var list<string>
     */
    public $files = [
        __DIR__ . '/../Common/functions.php',
    ];

    /**
     * Helpers loaded on every request.
     *
     * @var list<string>
     */
    public $helpers = [
        'text',
        'form',
    ];
}
