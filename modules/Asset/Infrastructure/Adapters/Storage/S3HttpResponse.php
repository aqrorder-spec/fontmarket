<?php

declare(strict_types=1);

namespace Modules\Asset\Infrastructure\Adapters\Storage;

/**
 * S3 HTTP response envelope (transport seam DTO).
 *
 * The headers map (AST-DC-06, batch C) is OPTIONAL and lowercase-keyed —
 * transports that capture response headers populate it (content-length on
 * HEAD answers the sizeBytes() seam); the pre-existing two-argument shape
 * stays valid for every existing caller.
 *
 */
final class S3HttpResponse
{
    /** @var array<string, string> lowercase name => value */
    private array $headers;

    /**
     * @param array<string, string> $headers name => value (keys normalized
     *                                       to lowercase so header() lookups
     *                                       are case-insensitive by shape)
     */
    public function __construct(
        public readonly int $status,
        public readonly string $body,
        array $headers = [],
    ) {
        $normalized = [];

        foreach ($headers as $name => $value) {
            $normalized[strtolower((string) $name)] = $value;
        }

        $this->headers = $normalized;
    }

    public function ok(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }

    public function header(string $lowercaseName): ?string
    {
        return $this->headers[strtolower($lowercaseName)] ?? null;
    }
}
