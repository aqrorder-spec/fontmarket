<?php

declare(strict_types=1);

namespace Modules\Catalog\Domain\Exceptions;

use Common\State\InvalidTransitionException;
use RuntimeException;

/**
 * Product state transition rejected by the TransitionGuard allowed-map
 * (CAT-007; PRD §6.3: every transition validates actor, current state, reason).
 *
 * @covers CAT-007
 */
final class InvalidProductState extends RuntimeException
{
    public static function fromTransitionFailure(InvalidTransitionException $exception): self
    {
        return new self($exception->getMessage(), 0, $exception);
    }

    public static function reasonRequired(string $action): self
    {
        return new self(sprintf('A reason is required for "%s".', $action));
    }
}
