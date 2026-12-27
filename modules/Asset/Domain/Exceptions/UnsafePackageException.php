<?php

declare(strict_types=1);

namespace Modules\Asset\Domain\Exceptions;

use RuntimeException;

/**
 * S3-M13-B: the typed refusal for the SAFE package extraction — any
 * unsafe/oversized/colliding archive condition, the fail-closed
 * workspace posture. The caller's master path is never affected (the
 * extractor owns ONLY its own workspace).
 *
 * @covers S3-M13
 */
final class UnsafePackageException extends RuntimeException
{
    /** The named-condition factory (the violation wordings follow the M05 inspector's vocabulary). */
    public static function unsafe(string $reason): self
    {
        return new self('The package was refused: ' . $reason . '.');
    }
}
