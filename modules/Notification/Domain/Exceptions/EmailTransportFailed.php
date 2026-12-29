<?php

declare(strict_types=1);

namespace Modules\Notification\Domain\Exceptions;

use RuntimeException;
use Throwable;

/**
 * PM5-REM-02 (PM-AUD-05 PM5-NOT-02a): the email transport failure as a
 * TYPED rethrow — the failure must reach the OutboxProcessor's budget
 * (5 attempts with backoff), never be swallowed into a recorded-attempt
 * "success" that marks the row processed.
 *
 * Finance's subscribers already run under this no-swallow posture
 * (PD-01, plan 2026-12-25); the email subscriber joins them.
 */
final class EmailTransportFailed extends RuntimeException
{
    public function __construct(
        public readonly int $outboxEventId,
        string $message,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    /**
     * @param Throwable $cause the transport's own failure
     */
    public static function forEvent(int $outboxEventId, Throwable $cause): self
    {
        // VARCHAR(500) budget for the row's last_error: the truncated
        // transport message rides the surface; the full cause rides
        // `previous` for the logs.
        return new self(
            $outboxEventId,
            mb_substr($cause->getMessage(), 0, 500),
            $cause,
        );
    }
}
