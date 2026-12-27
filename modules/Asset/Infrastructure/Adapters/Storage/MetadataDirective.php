<?php

declare(strict_types=1);

namespace Modules\Asset\Infrastructure\Adapters\Storage;

/**
 * S3-M04 (AST-S3-02): the CopyObject metadata directive.
 *
 * - COPY    the S3 default: the target object inherits the SOURCE
 *           object's metadata — the frozen legacy contract of the
 *           options-less copy() call (the S3-M02 seal posture).
 * - REPLACE the target object is STAMPED with the caller's validated
 *           metadata (contentType / contentDisposition / cacheControl
 *           ride the CopyObject request as x-amz-metadata-directive:
 *           REPLACE + the standard HTTP metadata headers, all covered
 *           by the SigV4 canonical request).
 */
enum MetadataDirective: string
{
    case COPY = 'COPY';
    case REPLACE = 'REPLACE';
}
