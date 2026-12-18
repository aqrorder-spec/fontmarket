<?php

declare(strict_types=1);

namespace Modules\Asset\Domain\Enums;

/**
 * Upload lifecycle machine (PRD §6.8 "Upload lifecycle"; STR-004/STR-006).
 *
 * Success path:
 *   initiated -> uploading -> uploaded -> quarantined -> scanning -> validated -> ready
 * Fail paths:
 *   uploading -> failed            (transport-level failure: size/checksum mismatch)
 *   scanning  -> rejected          (inspection/scanner verdict rejected)
 *   validated -> rejected          (integrity/metadata check failed)
 *
 * Transitions are validated by Common\State\TransitionGuard with the
 * allowed-map in Modules\Asset\Domain\State\UploadTransitions and may only
 * be executed through domain use cases (PRD §6.3 note).
 *
 * STR-006 invariant: `ready` is reachable ONLY through `validated`, i.e. an
 * asset can never become ready before the scanning/inspection stage has
 * completed with a passing verdict.
 *
 * @covers STR-004 STR-006 STR-007
 */
enum UploadStatus: string
{
    /** Server created the upload session + staging key (no bytes yet). */
    case INITIATED = 'initiated';

    /** Client is transferring bytes (app-mediated POST or presigned PUT). */
    case UPLOADING = 'uploading';

    /** All bytes received and staged in quarantine; version row exists. */
    case UPLOADED = 'uploaded';

    /** Object sealed in quarantine/staging class awaiting inspection. */
    case QUARANTINED = 'quarantined';

    /** Inspection/scanning in progress (scanner seam runs here). */
    case SCANNING = 'scanning';

    /** Scan passed; integrity/metadata validation is the last gate. */
    case VALIDATED = 'validated';

    /** Terminal success: version key frozen, asset usable (STR-007). */
    case READY = 'ready';

    /** Terminal transport failure (size/checksum mismatch, aborted transfer). */
    case FAILED = 'failed';

    /** Terminal content rejection (scan or integrity/metadata failure). */
    case REJECTED = 'rejected';

    /** Terminal states: no outgoing transition is allowed in the PRD map. */
    public function isTerminal(): bool
    {
        return $this === self::READY || $this === self::FAILED || $this === self::REJECTED;
    }

    /**
     * Pre-ready quarantine window: the object sits in quarantine-staging and
     * is not usable/publishable in any way (STR-004/STR-006).
     */
    public function isPreReady(): bool
    {
        return ! $this->isTerminal();
    }

    /**
     * @return list<string> All case values (TransitionGuard::assertValidCase input).
     */
    public static function caseValues(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }
}
