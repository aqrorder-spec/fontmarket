<?php

declare(strict_types=1);

namespace Modules\Delivery\Domain\Exceptions;

/**
 * Download grant not found — ALSO the deliberate response for a foreign
 * buyer's grant ref (invariant 8: knowing the ref is not enough; the
 * existence of another buyer's grant is never revealed, so both cases
 * share one indistinguishable 404-shaped outcome).
 *
 * @covers STR-008
 */
final class GrantNotFound extends \RuntimeException
{
    public static function forRef(string $grantRef): self
    {
        return new self(sprintf('Download grant "%s" was not found.', $grantRef));
    }
}
