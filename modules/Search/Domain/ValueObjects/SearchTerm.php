<?php

declare(strict_types=1);

namespace Modules\Search\Domain\ValueObjects;

use Modules\Search\Domain\Exceptions\InvalidSearchTerm;

/**
 * Sanitized free-text search term (SRC-001).
 *
 * Sanitization is deliberately conservative: control characters are stripped,
 * whitespace collapsed, the term trimmed, and the length bounded. The raw
 * user input never reaches SQL unescaped — the adapter escapes/binds via
 * the connection (FULLTEXT MATCH) or the query builder (LIKE fallback).
 *
 * Empty-after-sanitization input is NOT a term: callers use
 * fromUserInputOrNull() for the optional-term case and treat null as
 * "filter-only search".
 *
 * @covers SRC-001
 */
final class SearchTerm
{
    /** Bounded input length (PRD §27.2 rule 6 spirit; exact cap is a technical guard, not business policy). */
    public const MAX_LENGTH = 120;

    private function __construct(
        private readonly string $value,
    ) {
    }

    /**
     * @throws InvalidSearchTerm when the sanitized term is empty or too long
     */
    public static function fromUserInput(string $raw): self
    {
        $normalized = self::normalize($raw);

        if ($normalized === '') {
            throw InvalidSearchTerm::emptyTerm();
        }

        if (mb_strlen($normalized) > self::MAX_LENGTH) {
            throw InvalidSearchTerm::tooLong(self::MAX_LENGTH);
        }

        return new self($normalized);
    }

    /**
     * Blank input resolves to null (filter-only search); overlong input still
     * throws — silent truncation would misreport what the user asked for.
     *
     * @throws InvalidSearchTerm when the sanitized term is too long
     */
    public static function fromUserInputOrNull(string $raw): ?self
    {
        $normalized = self::normalize($raw);

        if ($normalized === '') {
            return null;
        }

        if (mb_strlen($normalized) > self::MAX_LENGTH) {
            throw InvalidSearchTerm::tooLong(self::MAX_LENGTH);
        }

        return new self($normalized);
    }

    /** Sanitized term as stored/searched. */
    public function value(): string
    {
        return $this->value;
    }

    /** Lowercased form — the analytics hashing input (stable, locale-safe). */
    public function normalizedForHash(): string
    {
        return mb_strtolower($this->value, 'UTF-8');
    }

    public function length(): int
    {
        return mb_strlen($this->value);
    }

    public function __toString(): string
    {
        return $this->value;
    }

    /**
     * Strip ASCII control characters (keeps printable + multibyte content),
     * collapse runs of whitespace to single spaces, trim ends.
     */
    private static function normalize(string $raw): string
    {
        $stripped = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $raw) ?? '';
        $collapsed = preg_replace('/\s+/u', ' ', $stripped) ?? '';

        return trim($collapsed);
    }
}
