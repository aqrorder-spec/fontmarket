<?php

declare(strict_types=1);

namespace Modules\Settings\Domain\Entities;

/**
 * Metadata record describing ONE runtime business setting (PRD §13.2 table,
 * REA-MAP §3 module 18). The definition is the single source shared by the
 * admin form, CI4 validation rules and the typed SettingsService accessors —
 * there is no second registry anywhere in the module.
 *
 * Only NON-SECRET business values may be described here (PRD §13.1 hard
 * rule): API keys, AWS credentials, webhook secrets and tokens stay in env
 * and MUST NEVER become SettingDefinitions.
 *
 * Persistence is NOT this module's concern: values live in the
 * codeigniter4/settings package table (its own vendor migration, runs at
 * the owner `spark migrate --all` gate — PLAN §3 note 16). This module
 * ships NO settings migration of its own.
 */
final class SettingDefinition
{
    public const TYPE_STRING  = 'string';
    public const TYPE_DECIMAL = 'decimal';
    public const TYPE_INT     = 'int';
    public const TYPE_BOOL    = 'bool';
    public const TYPE_ARRAY   = 'array';

    /**
     * @param string      $key        short key, e.g. 'siteName' (no context prefix)
     * @param string      $type       one of the TYPE_* constants
     * @param mixed       $default    catalog default (null allowed = "off")
     * @param string      $label      human label for the admin form
     * @param string      $description semantic description for the admin form
     * @param int|null    $min        lower bound for int/decimal types
     * @param int|null    $max        upper bound for int/decimal types
     * @param int|null    $maxLength  max string length for string types
     * @param list<string>|null $allowList closed allow-list for scalar values
     * @param bool        $isSecret   ALWAYS false by module rule (docblock
     *                                guard: secrets stay in env, PRD §13.1)
     * @param string      $tbd        TBD marker for the default (TBD discipline,
     *                                e.g. 'DEC-001'); empty = no open decision
     */
    public function __construct(
        public readonly string $key,
        public readonly string $type,
        public readonly mixed $default,
        public readonly string $label,
        public readonly string $description,
        public readonly ?int $min = null,
        public readonly ?int $max = null,
        public readonly ?int $maxLength = null,
        public readonly ?array $allowList = null,
        public readonly bool $isSecret = false,
        public readonly string $tbd = '',
    ) {
    }

    /**
     * Fully-qualified storage key with the codeigniter4/settings context
     * prefix, e.g. 'Marketplace.siteName' (all keys namespaced
     * 'Marketplace.*' — SettingStoreInterface contract).
     */
    public function qualifiedKey(): string
    {
        return 'Marketplace.' . $this->key;
    }

    /**
     * Closed allow-list for the select-style admin input (null = free-form).
     *
     * @return list<string>|null
     */
    public function allowList(): ?array
    {
        return $this->allowList;
    }
}
