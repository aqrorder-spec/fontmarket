<?php

declare(strict_types=1);

namespace Modules\Asset\Infrastructure\Adapters\Storage;

/**
 * S3 transport seam (ADR-0022): ONE method — send(method, absolute url,
 * headers, body) -> {status, body}. The production implementation is
 * cURL (TLS verification ON, timeouts, no redirects); adapter tests
 * script responses through a fake (MOCK lanes — they prove request
 * shapes/response mappings, never live connectivity; S3 verification
 * with real credentials is owner-side work).
 *
 * @param array<string, string> $headers
 */
interface S3HttpTransport
{
    /** @throws S3TransportFailure transport-level failure (connect/TLS/timeout) */
    public function send(string $method, string $url, array $headers, string $body): S3HttpResponse;

    /**
     * S3-M03 STREAMING lane: the response BODY bytes flow directly into
     * the caller-owned writable destination — the body never becomes a
     * PHP string (the buffered send() lane above stays for
     * metadata/HEAD/PUT/DELETE operations whose bodies are tiny or
     * caller-authored).
     *
     * The optional in-flight byte cap aborts the transfer (an
     * S3TransportFailure marked isSizeCap()) the moment the received
     * byte count would exceed it — an INDETERMINATE object size can
     * never overflow the worker (AST-S3-05).
     *
     * The returned envelope carries the STATUS and the captured headers
     * with an EMPTY body (the bytes went to the destination).
     *
     * @param resource $destination caller-owned writable stream
     * @param array<string, string> $headers
     *
     * @throws S3TransportFailure transport-level failure (connect/TLS/timeout or the size-cap abort)
     */
    public function sendToStream(string $method, string $url, array $headers, string $body, $destination, ?int $maxBytes): S3HttpResponse;
}
