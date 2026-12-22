<?php

declare(strict_types=1);

namespace Tests\Support\Payment;

use Modules\Payment\Infrastructure\Adapters\PayPal\PayPalHttpTransport;
use Modules\Payment\Infrastructure\Adapters\PayPal\PayPalHttpResponse;
use Modules\Payment\Infrastructure\Adapters\PayPal\PayPalTransportFailure;

/**
 * Scripted PayPal transport — a MOCK (owner requirement: label mock
 * tests clearly; these lanes prove request/response CONTRACTS of the
 * PayPal adapter, never live connectivity; sandbox/live verification
 * is owner-side per docs/audit/EXTERNAL-INTEGRATION-PLAN.md).
 *
 * Responses are queued per call (FIFO); a queued Throwable is thrown
 * instead of a response. Every request is recorded for assertions
 * (method, url, headers, body).
 */
final class PayPalFakeTransport implements PayPalHttpTransport
{
    /** @var list<PayPalHttpResponse|PayPalTransportFailure> */
    private array $scripted = [];

    /** @var list<array{method: string, url: string, headers: array<string, string>, body: string}> */
    private array $requests = [];

    public function queue(PayPalHttpResponse|PayPalTransportFailure ...$responses): void
    {
        foreach ($responses as $response) {
            $this->scripted[] = $response;
        }
    }

    /** Queue a JSON response. */
    public function queueJson(int $status, array $body): void
    {
        $this->scripted[] = new PayPalHttpResponse($status, (string) json_encode($body, JSON_UNESCAPED_SLASHES));
    }

    public function queueFailure(): void
    {
        $this->scripted[] = PayPalTransportFailure::forSend('POST', '/scripted', 'connection refused by test');
    }

    public function send(string $method, string $url, array $headers, string $body): PayPalHttpResponse
    {
        $this->requests[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];

        $next = array_shift($this->scripted);

        if ($next === null) {
            throw new \RuntimeException('PayPalFakeTransport: no scripted response left (unexpected call).');
        }

        if ($next instanceof PayPalTransportFailure) {
            throw $next;
        }

        return $next;
    }

    /** @return list<array{method: string, url: string, headers: array<string, string>, body: string}> */
    public function requests(): array
    {
        return $this->requests;
    }

    /** Request count issued to the transport so far. */
    public function callCount(): int
    {
        return count($this->requests);
    }

    /** Parsed JSON body of the nth request (0-based). */
    public function requestBody(int $index): ?array
    {
        $raw = $this->requests[$index]['body'] ?? null;

        if ($raw === null) {
            return null;
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : null;
    }

    /** Header value of the nth request (case-sensitive name match). */
    public function header(int $index, string $name): string
    {
        return (string) ($this->requests[$index]['headers'][$name] ?? '');
    }

    /** URL of the nth request. */
    public function url(int $index): string
    {
        return (string) ($this->requests[$index]['url'] ?? '');
    }
}
