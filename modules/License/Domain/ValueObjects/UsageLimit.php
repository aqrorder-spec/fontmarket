<?php

declare(strict_types=1);

namespace Modules\License\Domain\ValueObjects;

use InvalidArgumentException;

/**
 * Usage-limit value object for a platform-approved license template (LIC-001:
 * every license option carries "batas penggunaan" / usage limits).
 *
 * PRD §6.7 names EXAMPLE dimensions only ("Contoh dimensi lisensi yang mungkin
 * dipakai: desktop, webfont, app, ePub, server, broadcast, atau jenis lain")
 * and requires the Product Owner to ratify names, limits, units and pricing
 * (DEC-013: license taxonomy TBD). This VO therefore models a limit as a
 * (kind, count) pair with an OPEN kind set: the constants mirror the PRD's
 * example list so persistence columns and UI stay aligned, but no enum or
 * allowlist freezes the taxonomy. Business terms are supplied purely by data
 * (license_templates rows), never by code.
 *
 * @covers LIC-001
 */
final class UsageLimit
{
    /**
     * PRD §6.7 example dimensions -> nullable INT columns in license_templates.
     * "atau jenis lain" (or other kinds): extension = add column + constant.
     */
    public const KIND_DESKTOP   = 'desktop';
    public const KIND_WEBFONT   = 'webfont';
    public const KIND_APP       = 'app';
    public const KIND_EPUB      = 'epub';
    public const KIND_SERVER    = 'server';
    public const KIND_BROADCAST = 'broadcast';

    /** Kinds currently representable by license_templates columns. */
    public const KNOWN_KINDS = [
        self::KIND_DESKTOP,
        self::KIND_WEBFONT,
        self::KIND_APP,
        self::KIND_EPUB,
        self::KIND_SERVER,
        self::KIND_BROADCAST,
    ];

    /** kind -> column map (single source for entity<->row mapping). */
    public const LIMIT_COLUMNS = [
        self::KIND_DESKTOP   => 'desktop_limit',
        self::KIND_WEBFONT   => 'webfont_limit',
        self::KIND_APP       => 'app_limit',
        self::KIND_EPUB      => 'epub_limit',
        self::KIND_SERVER    => 'server_limit',
        self::KIND_BROADCAST => 'broadcast_limit',
    ];

    /**
     * Upper bound for a single limit (fits INT UNSIGNED and the 9-digit form
     * input rule). Semantics/units remain TBD (PRD §6.7, DEC-013).
     */
    public const LIMIT_MAX = 999_999_999;

    private function __construct(
        public readonly string $kind,
        public readonly int $limit,
    ) {
        if (! preg_match('/^[a-z][a-z0-9_]{0,63}$/', $kind)) {
            throw new InvalidArgumentException(sprintf('Invalid usage-limit kind "%s".', $kind));
        }

        if ($limit < 0 || $limit > self::LIMIT_MAX) {
            throw new InvalidArgumentException(sprintf(
                'Usage limit for "%s" must be between 0 and %d, got %d.',
                $kind,
                self::LIMIT_MAX,
                $limit,
            ));
        }
    }

    /**
     * Null limit means "limit not expressed for this kind" (TBD semantics,
     * PRD §6.7) -> the caller stores NULL in that column.
     */
    public static function fromKind(string $kind, ?int $limit): ?self
    {
        if ($limit === null) {
            return null;
        }

        return new self($kind, $limit);
    }

    /**
     * Build from a snake_case column value, e.g. ('desktop_limit', 5).
     * Column names are derived from the kind, never trusted from input.
     */
    public static function fromColumnValue(string $column, ?int $value): ?self
    {
        $kind = array_search($column, self::LIMIT_COLUMNS, true);

        if ($kind === false) {
            throw new InvalidArgumentException(sprintf('Unknown usage-limit column "%s".', $column));
        }

        return self::fromKind((string) $kind, $value);
    }

    /** Column name this limit persists to (derived, not caller-supplied). */
    public function column(): string
    {
        return self::LIMIT_COLUMNS[$this->kind]
            ?? throw new InvalidArgumentException(sprintf('No column mapped for kind "%s".', $this->kind));
    }

    public function equals(self $other): bool
    {
        return $this->kind === $other->kind && $this->limit === $other->limit;
    }

    /** @return array{kind: string, limit: int} */
    public function toArray(): array
    {
        return ['kind' => $this->kind, 'limit' => $this->limit];
    }
}
