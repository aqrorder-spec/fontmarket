<?php

declare(strict_types=1);

namespace Modules\Asset\Domain\Enums;

/**
 * Cleanup job outcome (S3-M09 / AST-S3-07):
 *
 *   PENDING — durable retry work (bounded exponential backoff).
 *   DONE    — the delete succeeded; the row is closed evidence.
 *   DEAD    — the terminal dead-letter state after the attempt
 *             ceiling; operator visibility via the audit row.
 *
 * @covers S3-M09
 */
enum CleanupJobStatus: string
{
    case PENDING = 'pending';
    case DONE = 'done';
    case DEAD = 'dead';
}
