<?php

declare(strict_types=1);

namespace Modules\Notification\Domain\Enums;

/**
 * Outcome of one email delivery attempt (notification_attempts.status).
 *
 *   sent    — transport accepted the message;
 *   failed  — transport rejected or raised (error captured, truncated 500);
 *   skipped — no email was even attempted: event unmapped, payload carries no
 *             recipient id key, or the recipient user has no address.
 *             Skipped is a recorded non-delivery, not a delivery error.
 *
 * Attempt rows are immutable log records — every case is terminal here.
 */
enum AttemptStatus: string
{
    case Sent = 'sent';
    case Failed = 'failed';
    case Skipped = 'skipped';
}
