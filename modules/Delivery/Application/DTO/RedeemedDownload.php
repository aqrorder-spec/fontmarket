<?php

declare(strict_types=1);

namespace Modules\Delivery\Application\DTO;

/**
 * Redemption result of the proxied delivery flow (STR-008): the
 * server-held object key + presentation facts for the stream response.
 *
 * The object key stays inside the server boundary — the controller
 * resolves it against the storage seam and never echoes it; the grant
 * array is the ViewModel-safe DownloadGrant::toArray() snapshot at
 * redemption time (no object key, no URL — PRD §6.12).
 *
 * @covers STR-008
 */
final class RedeemedDownload
{
    /**
     * @param array<string, mixed> $grant ViewModel-safe grant snapshot
     */
    public function __construct(
        public readonly string $objectKey,
        public readonly string $contentType,
        public readonly string $fileName,
        public readonly array $grant,
        public readonly string $deliveryMode,
    ) {
    }
}
