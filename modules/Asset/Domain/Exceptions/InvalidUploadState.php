<?php

declare(strict_types=1);

namespace Modules\Asset\Domain\Exceptions;

use Common\State\InvalidTransitionException;
use RuntimeException;

/**
 * Upload lifecycle machine violation surfaced to Presentation (wraps the
 * kernel InvalidTransitionException semantics; mirrors the Creator module's
 * InvalidApplicationState pattern).
 *
 * @covers STR-006
 */
final class InvalidUploadState extends RuntimeException
{
    public static function fromTransitionFailure(InvalidTransitionException $exception): self
    {
        return new self(
            sprintf(
                'Upload lifecycle transition rejected: %s (from "%s" to "%s").',
                $exception->getMessage(),
                $exception->from,
                $exception->to,
            ),
            previous: $exception,
        );
    }

    /**
     * AST-DC-08: the session's TTL window is closed — completion must fail
     * closed (the row is left untouched: expired pre-completion rows are
     * `asset:purge-sessions` material, never mutated by a refusal).
     */
    public static function sessionExpired(string $expiresAt, string $now): self
    {
        return new self(sprintf(
            'Upload session expired at "%s" (checked at "%s") — start a new upload session (STR-005 TTL).',
            $expiresAt,
            $now,
        ));
    }

    /**
     * S3-M02: a session that already completed (or failed/rejected) is no
     * longer active — a direct-upload capability may never be issued for
     * machine history.
     */
    public static function sessionNotActive(string $status): self
    {
        return new self(sprintf(
            'Upload session is no longer active (status "%s") — capabilities are issued only for initiated/uploading sessions.',
            $status,
        ));
    }
}
