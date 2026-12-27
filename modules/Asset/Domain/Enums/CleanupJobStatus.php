<?php

declare(strict_types=1);

namespace Modules\Asset\Domain\Enums;

/**
 * Cleanup job outcome (S3-M09 / AST-S3-07; the S3-M15 claim/lease):
 *
 *   PENDING — durable retry work (bounded exponential backoff).
 *   CLAIMED — S3-M15: a worker holds the lease (next_attempt_at rides
 *             the lease expiry); invisible to other workers while the
 *             lease lives, recoverable by the SAME claim CAS once it
 *             elapses (a crashed worker's row is never lost).
 *   DONE    — the delete succeeded; the row is closed evidence.
 *   DEAD    — the terminal dead-letter state after the attempt
 *             ceiling; operator visibility via the audit row.
 *
 * @covers S3-M09 S3-M15
 */
enum CleanupJobStatus: string
{
    case PENDING = 'pending';

    case CLAIMED = 'claimed';

    case DONE = 'done';

    case DEAD = 'dead';
}
