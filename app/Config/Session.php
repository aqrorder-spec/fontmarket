<?php

namespace Config;

use CodeIgniter\Config\BaseConfig;
use CodeIgniter\Session\Handlers\FileHandler;

/**
 * Session baseline: file-based, hardened cookie name (PRD §14.1 Layer 1).
 * Regeneration on privilege change is handled by Shield + our filters.
 * Cookie transport/security attributes are configured in Config\Cookie.
 */
class Session extends BaseConfig
{
    /**
     * The session handler.
     */
    public string $driver = FileHandler::class;

    /**
     * Session cookie name (FontMarket-specific).
     */
    public string $cookieName = 'fontmarket_session';

    /**
     * Session expiration in seconds (2h idle).
     */
    public int $expiration = 7200;

    /**
     * Where to save sessions on the file system.
     */
    public string $savePath = WRITEPATH . 'session';

    /**
     * Match user IP for sessions?
     */
    public bool $matchIP = false;

    /**
     * Time to regenerate the session ID (seconds).
     */
    public int $timeToUpdate = 300;

    /**
     * Destroy session on regeneration?
     */
    public bool $regenerateDestroy = false;

    /**
     * Database group for DB sessions (unused with FileHandler).
     */
    public ?string $DBGroup = null;

    public int $lockRetryInterval = 100_000;

    public int $lockMaxRetries = 300;
}
