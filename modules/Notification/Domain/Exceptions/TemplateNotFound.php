<?php

declare(strict_types=1);

namespace Modules\Notification\Domain\Exceptions;

/**
 * Raised when an explicitly-required template key has no row (e.g. the
 * TemplateCrud active-toggle targets a key that was never saved). The email
 * dispatch path deliberately does NOT throw this — it renders the neutral
 * fallback instead (DEC-013).
 */
final class TemplateNotFound extends \RuntimeException
{
    public static function forKey(string $templateKey): self
    {
        return new self(sprintf('Notification template "%s" was not found.', $templateKey));
    }
}
