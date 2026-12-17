<?php

declare(strict_types=1);

namespace Modules\Creator\Domain\Exceptions;

use Common\State\InvalidTransitionException;
use RuntimeException;

/**
 * Creator application state machine violation surfaced to Presentation
 * (wraps/extends the kernel InvalidTransitionException semantics).
 *
 * @covers CRT-001 CRT-003
 */
final class InvalidApplicationState extends RuntimeException
{
    public static function fromTransitionFailure(InvalidTransitionException $exception): self
    {
        return new self(
            sprintf(
                'Creator application transition rejected: %s (from "%s" to "%s").',
                $exception->getMessage(),
                $exception->from,
                $exception->to,
            ),
            previous: $exception,
        );
    }
}
