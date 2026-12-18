<?php

declare(strict_types=1);

namespace Modules\Notification\Domain\Exceptions;

/**
 * Raised when an outbox_events row a drain/mutation targets no longer exists
 * (concurrent deletion or stale id). The processor treats this as an anomaly
 * to log, never as a retry condition.
 */
final class OutboxRowNotFound extends \RuntimeException
{
    public static function forId(int $id): self
    {
        return new self(sprintf('Outbox event row #%d was not found.', $id));
    }
}
