<?php

declare(strict_types=1);

namespace Modules\Asset\Domain\Exceptions;

use Common\State\InvalidTransitionException;
use RuntimeException;

/**
 * Upload lifecycle machine violation surfaced to Presentation (wraps the
 * kernel InvalidTransitionException semantics; mirrors the Creator module's
 * InvalidApplicationState pattern).
 *
 * @covers STR-006
 */
final class InvalidUploadState extends RuntimeException
{
    public static function fromTransitionFailure(InvalidTransitionException $exception): self
    {
        return new self(
            sprintf(
                'Upload lifecycle transition rejected: %s (from "%s" to "%s").',
                $exception->getMessage(),
                $exception->from,
                $exception->to,
            ),
            previous: $exception,
        );
    }
}
