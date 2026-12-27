<?php

declare(strict_types=1);

namespace Modules\Asset\Domain\Enums;

/**
 * The object-intent ledger's state machine (S3-M12):
 *
 *   pending ──(the reference exists now)──────────▶ referenced
 *      │
 *      └─(past grace, unreferenced at the re-check)▶ cleanup_pending ──▶ done | dead
 *
 * `pending` rows are recorded BEFORE the object-storage operation that
 * can orphan (the sealed promotion copy, the preview derivative PUT);
 * the reconciler moves them. `done`/`dead` close the ledger row once
 * the M09 cleanup job it scheduled has closed.
 *
 * @covers S3-M12
 */
enum ObjectIntentState: string
{
    /** Recorded before the object-storage operation; the crash-window state. */
    case PENDING = 'pending';

    /** The expected reference exists — never cleanup material. */
    case REFERENCED = 'referenced';

    /** Unreferenced past grace — the durable cleanup job is scheduled. */
    case CLEANUP_PENDING = 'cleanup_pending';

    /** The scheduled cleanup closed (or the operation never landed). */
    case DONE = 'done';

    /** The scheduled cleanup terminated dead — the operator lane. */
    case DEAD = 'dead';
}
