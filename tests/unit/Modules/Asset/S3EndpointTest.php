<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Asset;

use Modules\Asset\Infrastructure\Adapters\Storage\S3Endpoint;
use Tests\Support\TestCase;

/**
 * HARN-08 lanes: the canonical bare host[:port] contract for
 * `asset.s3.endpoint` — THE one parser shared by S3SigV4Adapter
 * (fail-closed construction) and the harness target-isolation gate
 * (TARGET_NOT_ISOLATED). The adapter consumes the endpoint as a RAW
 * host string and prefixes its own scheme, so a scheme-prefixed
 * value would make the effective URL host the SCHEME token ("http"),
 * never the loopback the gate judged. Nothing but the exact
 * canonical form parses.
 *
 * @covers HARN-08 (docs/audit/HARNESS/HARNESS-AUDIT.md §10)
 */
final class S3EndpointTest extends TestCase
{
    // ----------------------------------------------------------------
    // Positive: the canonical bare forms
    // ----------------------------------------------------------------

    /** @return iterable<string, array{string, string, int|null}> */
    public static function canonicalEndpointProvider(): iterable
    {
        yield 'bare host' => ['s3.us-east-1.amazonaws.com', 's3.us-east-1.amazonaws.com', null];
        yield 'host with port' => ['127.0.0.1:9100', '127.0.0.1', 9100];
        yield 'hostname' => ['localhost', 'localhost', null];
        yield 'hostname with port' => ['localhost:9100', 'localhost', 9100];
        yield 'host is case-insensitive' => ['LOCALHOST:9100', 'localhost', 9100];
        yield 'host charset members (letters digits dot hyphen underscore)' => ['a-b_c.d9', 'a-b_c.d9', null];
        yield 'bracketed IPv6' => ['[::1]', '::1', null];
        yield 'bracketed IPv6 with port' => ['[::1]:9100', '::1', 9100];
        yield 'bracketed IPv4-mapped IPv6' => ['[::ffff:127.0.0.1]:9100', '::ffff:127.0.0.1', 9100];
        yield 'upper hex IPv6 is normalized' => ['[2001:DB8::1]:443', '2001:db8::1', 443];
        yield 'maximum port' => ['example.com:65535', 'example.com', 65535];
        yield 'minimum port' => ['example.com:1', 'example.com', 1];
    }

    /**
     * @dataProvider canonicalEndpointProvider
     *
     * @param int|null $port
     */
    public function testTheCanonicalBareFormsParse(string $endpoint, string $host, ?int $port): void
    {
        $parsed = S3Endpoint::parse($endpoint);

        self::assertNotNull($parsed, sprintf('"%s" is a canonical bare host[:port] endpoint', $endpoint));
        self::assertSame($host, $parsed['host']);
        self::assertSame($port, $parsed['port']);
    }

    // ----------------------------------------------------------------
    // Negative: every non-canonical form parses to null (reject fail-closed)
    // ----------------------------------------------------------------

    /** @return iterable<string, list<string>> */
    public static function nonCanonicalEndpointProvider(): iterable
    {
        // The HARN-08 forms: the adapter would build scheme://scheme://host
        yield 'http scheme prefix' => ['http://127.0.0.1:9100'];
        yield 'https scheme prefix' => ['https://127.0.0.1:9100'];
        yield 'ftp scheme prefix' => ['ftp://example.com'];

        // Path, query, fragment
        yield 'path' => ['127.0.0.1:9100/path'];
        yield 'query' => ['127.0.0.1:9100?query=1'];
        yield 'fragment' => ['127.0.0.1:9100#fragment'];
        yield 'path on a scheme-prefixed form' => ['http://127.0.0.1:9100/bucket'];

        // Userinfo
        yield 'userinfo' => ['user:pass@127.0.0.1:9100'];
        yield 'userinfo on a scheme-prefixed form' => ['http://user:pass@127.0.0.1:9100'];
        yield 'user without password' => ['user@127.0.0.1:9100'];

        // Whitespace (the parser judges the exact string — no trim inside)
        yield 'leading space' => [' 127.0.0.1:9100'];
        yield 'trailing space' => ['127.0.0.1:9100 '];
        yield 'interior space' => ['127.0.0.1 :9100'];
        yield 'tab' => ["127.0.0.1\t:9100"];

        // Empty / degenerate host and port forms
        yield 'empty string' => [''];
        yield 'empty host' => [':9100'];
        yield 'empty port' => ['127.0.0.1:'];
        yield 'non-numeric port' => ['127.0.0.1:abc'];
        yield 'zero port' => ['127.0.0.1:0'];
        yield 'out-of-range port' => ['127.0.0.1:65536'];
        yield 'six-digit port' => ['127.0.0.1:123456'];

        // IPv6 without brackets is NOT canonical (the colon is a port separator)
        yield 'unbracketed IPv6' => ['::1'];
        yield 'double colon host' => ['host::1000'];

        // Bracketed degenerate forms
        yield 'unclosed bracket' => ['[::1'];
        yield 'junk after bracket' => ['[::1]junk'];
        yield 'empty brackets' => ['[]:9100'];
    }

    /**
     * @dataProvider nonCanonicalEndpointProvider
     */
    public function testEveryNonCanonicalFormParsesToNull(string $endpoint): void
    {
        self::assertNull(
            S3Endpoint::parse($endpoint),
            sprintf('"%s" must NOT parse — only the canonical bare host[:port] form is accepted (HARN-08 fail-closed)', $endpoint),
        );
    }

    /** The parse is a pure function: same input, same answer, no state. */
    public function testParsingIsPureAndRepeatable(): void
    {
        self::assertSame(
            S3Endpoint::parse('127.0.0.1:9100'),
            S3Endpoint::parse('127.0.0.1:9100'),
        );

        self::assertNull(S3Endpoint::parse('http://127.0.0.1:9100'));
        self::assertNull(S3Endpoint::parse('http://127.0.0.1:9100'), 'and again — repeated denial is stable');
    }
}
