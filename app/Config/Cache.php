<?php

namespace Config;

use CodeIgniter\Config\BaseConfig;
use CodeIgniter\Cache\Handlers\DummyHandler;
use CodeIgniter\Cache\Handlers\FileHandler;
use CodeIgniter\Cache\Handlers\PredisHandler;
use CodeIgniter\Cache\Handlers\RedisHandler;

/**
 * Cache-aside baseline (PRD §15.2, Phase-6): the Common\Cache\CacheAside
 * kernel resolves THIS service — file handler for the committed MVP baseline,
 * Redis swap at deploy time via environment (ADR-0018: one shared version
 * counter across processes; predis/phpredis are framework suggests).
 * Cache is NEVER the source of truth for payments, entitlements, ownership
 * or ledger (PRD §15.2 rules, enforced by
 * tests/architecture/NoCacheInSourceOfTruthModulesTest).
 */
class Cache extends BaseConfig
{
    public array $validHandlers = [
        'dummy'    => DummyHandler::class,
        'file'     => FileHandler::class,
        'redis'    => RedisHandler::class,
        'predis'   => PredisHandler::class,
    ];

    /**
     * The default handler used.
     */
    public string $handler = 'file';

    /**
     * The backup handler if the first choice is unavailable.
     */
    public string $backupHandler = 'dummy';

    /**
     * Cache key prefix (namespaced; bump version to invalidate).
     */
    public string $prefix = 'fontmarket_v1_';

    /**
     * Default TTL seconds (per-surface TTLs are set by callers, PRD §15.2).
     */
    public int $ttl = 60;

    /**
     * Reserved characters not allowed in keys.
     */
    public string $reservedCharacters = '{}()/\@:';

    public array $file = [
        'storePath' => WRITEPATH . 'cache/',
    ];

    public array $memcached = [
        'host' => '127.0.0.1',
        'port' => 11211,
        'weight' => 1,
        'persistent' => false,
    ];

    public array $redis = [
        'host'     => '127.0.0.1',
        'password' => null,
        'port'     => 6379,
        'timeout'  => 0,
        'database' => 0,
    ];

    /**
     * Web Page Caching: whether the URL query string participates in the
     * output-cache key. false = disabled (framework default).
     *
     * @var bool|list<string>
     */
    public $cacheQueryString = false;

    /**
     * HTTP status codes allowed into the page cache (PageCache filter).
     * [] = framework default (cache all status codes).
     *
     * @var list<int>
     */
    public array $cacheStatusCodes = [];
}
