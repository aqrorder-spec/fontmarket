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
