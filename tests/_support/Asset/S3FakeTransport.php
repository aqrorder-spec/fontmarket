<?php

declare(strict_types=1);

namespace Tests\Support\Asset;

use Modules\Asset\Infrastructure\Adapters\Storage\S3HttpTransport;
use Modules\Asset\Infrastructure\Adapters\Storage\S3HttpResponse;
use Modules\Asset\Infrastructure\Adapters\Storage\S3TransportFailure;

/**
 * Scripted S3 transport — a MOCK (owner rule: label mock tests
 * clearly). Adapter lanes prove request/response CONTRACTS only;
 * live S3 verification is owner-side per
 * docs/audit/EXTERNAL-INTEGRATION-PLAN.md.
 *
 * S3-M03: the S3HttpTransport seam gains the STREAMING lane
 * sendToStream() — the fake writes the scripted body to the
 * destination in 8KB chunks and enforces the in-flight byte cap
 * exactly like the cURL production side (a contract-level simulation
 * of "the bytes go to the caller-owned stream, never a PHP body
 * string").
 */
final class S3FakeTransport implements S3HttpTransport
{
    private const STREAM_CHUNK_BYTES = 8192;

    /** @var list<S3HttpResponse|S3TransportFailure> */
    private array $scripted = [];

    /** @var list<array{method: string, url: string, headers: array<string, string>, body: string, streamed: bool}> */
    private array $requests = [];

    /** @var int sendToStream() invocation count (the streaming lane) */
    public int $streamCalls = 0;

    public function queue(S3HttpResponse|S3TransportFailure ...$responses): void
    {
        foreach ($responses as $response) {
            $this->scripted[] = $response;
        }
    }

    public function queueResponse(int $status, string $body = '', array $headers = []): void
    {
        $this->scripted[] = new S3HttpResponse($status, $body, $headers);
    }

    public function queueFailure(): void
    {
        $this->scripted[] = S3TransportFailure::forSend('POST', 's3-endpoint', 'connection refused by test');
    }

    public function send(string $method, string $url, array $headers, string $body): S3HttpResponse
    {
        $this->requests[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body, 'streamed' => false];

        $next = array_shift($this->scripted);

        if ($next === null) {
            throw new \RuntimeException('S3FakeTransport: no scripted response left (unexpected call).');
        }

        if ($next instanceof S3TransportFailure) {
            throw $next;
        }

        return $next;
    }

    /**
     * The STREAMING lane (S3-M03): the scripted response's body bytes
     * flow to the caller-owned writable destination in 8KB chunks —
     * the returned response carries an EMPTY body (the bytes went to
     * the stream). The optional in-flight cap aborts the transfer
     * exactly like the cURL write-callback does.
     *
     * @param resource $destination
     * @param array<string, string> $headers
     */
    public function sendToStream(string $method, string $url, array $headers, string $body, $destination, ?int $maxBytes): S3HttpResponse
    {
        $this->streamCalls++;

        $this->requests[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => '', 'streamed' => true];

        $next = array_shift($this->scripted);

        if ($next === null) {
            throw new \RuntimeException('S3FakeTransport: no scripted response left (unexpected call).');
        }

        if ($next instanceof S3TransportFailure) {
            throw $next;
        }

        $payload = $next->body;

        if ($maxBytes !== null && strlen($payload) > $maxBytes) {
            throw S3TransportFailure::forSend($method, 'in-flight byte cap exceeded: ' . strlen($payload) . ' bytes > ' . $maxBytes . ' bytes cap');
        }

        $offset = 0;

        while ($offset < strlen($payload)) {
            $chunk = substr($payload, $offset, self::STREAM_CHUNK_BYTES);

            fwrite($destination, $chunk);
            $offset += strlen($chunk);
        }

        return new S3HttpResponse($next->status, '');
    }

    /** @return list<array{method: string, url: string, headers: array<string, string>, body: string, streamed: bool}> */
    public function requests(): array
    {
        return $this->requests;
    }

    public function header(int $index, string $name): string
    {
        return (string) ($this->requests[$index]['headers'][$name] ?? '');
    }

    public function url(int $index): string
    {
        return (string) ($this->requests[$index]['url'] ?? '');
    }

    public function body(int $index): string
    {
        return (string) ($this->requests[$index]['body'] ?? '');
    }

    public function callCount(): int
    {
        return count($this->requests);
    }

    /** @var int count of the BUFFERED send() lane requests (the whole-body string lane) */
    public function bufferedCalls(): int
    {
        return count(array_filter(
            $this->requests,
            static fn (array $request): bool => $request['streamed'] === false,
        ));
    }
}
