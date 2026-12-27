<?php

declare(strict_types=1);

namespace Modules\Asset\Infrastructure\Adapters\Storage;

/**
 * The typed in-flight/pre-download size-cap refusal (S3-M03, AST-S3-05):
 *
 *   - the PRE-DOWNLOAD refusal: the S3 adapter's bounded materialization
 *     (localReadablePath) HEADs the object first and refuses to ferry
 *     an over-bound object BEFORE a single byte transfers (the
 *     AST-DC-06 pattern extended from guards to the materialization
 *     itself);
 *   - the IN-FLIGHT abort: readToStream()'s optional byte cap aborts the
 *     transfer mid-stream when the object proves larger than expected —
 *     so an INDETERMINATE size (a HEAD that answered null) can never
 *     overflow the request worker.
 *
 * A dedicated subclass of StorageAdapterException so guards and delivery
 * paths can discriminate "refuse politely" (the policy guard message)
 * from generic read failures (the 404 lane).
 *
 * @covers S3-M03 (AST-S3-05/06)
 */
final class StorageSizeCapExceededException extends StorageAdapterException
{
}
