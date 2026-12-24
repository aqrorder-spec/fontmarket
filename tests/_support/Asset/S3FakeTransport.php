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
 */
final class S3FakeTransport implements S3HttpTransport
{
    /** @var list<S3HttpResponse|S3TransportFailure> */
    private array $scripted = [];

    /** @var list<array{method: string, url: string, headers: array<string, string>, body: string}> */
    private array $requests = [];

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
        $this->requests[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];

        $next = array_shift($this->scripted);

        if ($next === null) {
            throw new \RuntimeException('S3FakeTransport: no scripted response left (unexpected call).');
        }

        if ($next instanceof S3TransportFailure) {
            throw $next;
        }

        return $next;
    }

    /** @return list<array{method: string, url: string, headers: array<string, string>, body: string}> */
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
}
