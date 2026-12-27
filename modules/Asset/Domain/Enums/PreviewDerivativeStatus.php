<?php

declare(strict_types=1);

namespace Modules\Asset\Domain\Enums;

/**
 * Preview derivative outcome (S3-M06 / AST-S3-09):
 *
 *   GENERATED   — the derivative object exists under derived/ with all
 *                 facts persisted (checksum, size, MIME, parent linkage).
 *   UNAVAILABLE — the generation FAILED (toolchain absent/broken, the
 *                 output failed the deep gate, storage write failed);
 *                 the reason is recorded. The MASTER is untouched and
 *                 the row recovers on a later healthy run.
 *   DISABLED    — binary previews are disabled by policy; no object.
 *
 * @covers S3-M06
 */
enum PreviewDerivativeStatus: string
{
    case GENERATED = 'generated';
    case UNAVAILABLE = 'unavailable';
    case DISABLED = 'disabled';
}
