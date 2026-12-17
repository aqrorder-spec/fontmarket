<?php

declare(strict_types=1);

namespace Common\State;

use RuntimeException;

final class InvalidTransitionException extends RuntimeException
{
    public function __construct(
        public readonly string $from,
        public readonly string $to,
        public readonly ?string $context,
        string $reason = 'transition is not allowed from this state',
    ) {
        parent::__construct(sprintf(
            'Invalid transition %s -> %s%s: %s.',
            $from,
            $to,
            $context === null ? '' : (' (context: ' . $context . ')'),
            $reason,
        ));
    }
}
