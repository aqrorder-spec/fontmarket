<?php

declare(strict_types=1);

namespace Modules\Asset\Domain\Exceptions;

use RuntimeException;

/**
 * A compare-and-set upload-machine write lost its precondition: the row's
 * status no longer matches the in-memory expected status (AST-DC-02/08 —
 * concurrent `asset:process-queue` workers, or a purge deleting the row
 * mid-completion). The caller MUST NOT retry blindly: the canonical state
 * lives in the database and the session/version rows must be re-read.
 *
 * Distinct from InvalidUploadState (an ILLEGAL edge): this exception means
 * the edge may be legal for the ROW's CURRENT status — the in-memory view
 * was just stale.
 *
 * @covers STR-006
 */
final class UploadTransitionConflict extends RuntimeException
{
    public static function sessionRowMoved(int $sessionId, string $expected, string $actual): self
    {
        return new self(sprintf(
            'Upload session %d advanced concurrently (expected "%s", found "%s") — re-read the row before any retry.',
            $sessionId,
            $expected,
            $actual,
        ));
    }

    public static function versionRowMoved(int $versionId, string $expected, string $actual): self
    {
        return new self(sprintf(
            'Asset version %d advanced concurrently (expected "%s", found "%s") — re-read the row before any retry.',
            $versionId,
            $expected,
            $actual,
        ));
    }

    public static function versionRowVanished(int $versionId): self
    {
        return new self(sprintf(
            'Asset version %d no longer exists — the transition did not land.',
            $versionId,
        ));
    }

    public static function sessionRowVanished(int $sessionId): self
    {
        return new self(sprintf(
            'Upload session %d no longer exists (purged mid-flight?) — the completion did not land.',
            $sessionId,
        ));
    }
}
