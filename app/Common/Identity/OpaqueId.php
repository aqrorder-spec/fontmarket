<?php

declare(strict_types=1);

namespace Common\Identity;

use Random\Engine\Secure;
use Random\Randomizer;

/**
 * Opaque, server-generated identifier for public references and storage
 * object keys (PRD STR-002: client filenames are never the final key;
 * PRD §14.1 L5: object keys must not be guessable).
 */
final class OpaqueId
{
    private const ALPHABET = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';
    private const LENGTH = 22;

    private static ?Randomizer $randomizer = null;

    private function __construct(public readonly string $value)
    {
        if (preg_match('/^[0-9A-Za-z]{22}$/', $value) !== 1) {
            throw new \InvalidArgumentException('OpaqueId must be 22 base62 characters.');
        }
    }

    public static function generate(): self
    {
        self::$randomizer ??= new Randomizer(new Secure());

        $alphabet = self::ALPHABET;
        $id = '';

        for ($i = 0; $i < self::LENGTH; $i++) {
            $id .= $alphabet[self::$randomizer->getInt(0, 61)];
        }

        return new self($id);
    }

    public static function fromString(string $value): self
    {
        return new self($value);
    }

    /** Storage object key, e.g. private/m/{opaque}.otf (server-created, STR-002). */
    public function objectKey(string $prefix, string $extension): string
    {
        return $prefix . '/' . $this->value . '.' . ltrim($extension, '.');
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
