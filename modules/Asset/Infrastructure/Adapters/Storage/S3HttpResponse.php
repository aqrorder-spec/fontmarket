<?php

declare(strict_types=1);

namespace Modules\Asset\Infrastructure\Adapters\Storage;

/**
 * S3 HTTP response envelope (transport seam DTO).
 */
final class S3HttpResponse
{
    public function __construct(
        public readonly int $status,
        public readonly string $body,
    ) {
    }

    public function ok(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }
}
