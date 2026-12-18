<?php

declare(strict_types=1);

namespace Modules\License\Domain\Exceptions;

use RuntimeException;

/**
 * Thrown when a template's unique identity (name OR slug) is already taken
 * by another license_templates row (LIC-001; PRD §10.6: unique slug constraint).
 *
 * A single exception class covers both unique keys deliberately: both are
 * "template identity" collisions surfaced from the same use cases, and the
 * offending value rides in the message for presentation as a field error.
 *
 * @covers LIC-001
 */
final class TemplateNameTaken extends RuntimeException
{
    public static function forName(string $name): self
    {
        return new self(sprintf('A license template named "%s" already exists.', $name));
    }

    public static function forSlug(string $slug): self
    {
        return new self(sprintf('A license template with slug "%s" already exists.', $slug));
    }
}
