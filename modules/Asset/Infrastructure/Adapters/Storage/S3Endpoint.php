<?php

declare(strict_types=1);

namespace Modules\Asset\Infrastructure\Adapters\Storage;

/**
 * HARN-08: the canonical bare host[:port] contract for
 * `asset.s3.endpoint` — THE one parser shared by the S3 adapter
 * (fail-closed construction) and the harness target-isolation gate
 * (TARGET_NOT_ISOLATED). The adapter consumes the endpoint as a RAW
 * HOST STRING and prefixes its own scheme, so the only accepted
 * spelling is the exact value the transport will use:
 *
 *   host          [A-Za-z0-9._-]+            (s3.us-east-1.amazonaws.com)
 *   host:port     port = digits, 1..65535    (127.0.0.1:9100)
 *   [ipv6]        hex/colon/dot, bracketed   ([::1])
 *   [ipv6]:port                               ([::1]:9100)
 *
 * Everything else is NOT canonical and parses to null: scheme
 * prefixes (http://host — the adapter would build
 * scheme://scheme://host and the URL host would become the SCHEME
 * TOKEN, never the loopback), paths, queries, fragments, userinfo
 * (user:pass@host), ANY whitespace, an empty host, an
 * empty/non-numeric/out-of-range port, and unbracketed IPv6.
 *
 * The empty string is the caller's "no endpoint override" posture
 * (the adapter's AWS s3.<region>.amazonaws.com default) and parses
 * to null — both callers treat the empty case before parsing. No
 * trim happens in here: both callers (S3SigV4Adapter::
 * fromEnvironment, HarnessTargetSnapshot) trim upstream, so this
 * function judges the EXACT string it is given. Hosts are
 * case-insensitive and returned lowercase.
 *
 * Pure (the ReconcileRefundsExitCode / HarnessTargetIsolation
 * tested-layer convention): no I/O, no state.
 *
 * @covers HARN-08 (docs/audit/HARNESS/HARNESS-AUDIT.md §10)
 */
final class S3Endpoint
{
    private function __construct()
    {
    }

    /**
     * Parse the endpoint into its canonical host/port identity — the
     * same identity the transport URL will carry.
     *
     * @param string $endpoint the exact configured endpoint string
     *
     * @return array{host: string, port: int|null}|null null = NOT the canonical bare form (reject fail-closed)
     */
    public static function parse(string $endpoint): ?array
    {
        if ($endpoint === '') {
            return null;
        }

        // Bracketed IPv6: [::1] or [::1]:9100 — brackets are the only
        // way a colon-bearing host can be canonical. PREG_UNMATCHED_AS_NULL:
        // an unmatched optional port group is NULL, never a silently
        // absent key (the cd42fa1 CI-feedback lesson).
        if (preg_match('#^\[(?P<host>[0-9A-Fa-f:.]+)\](?::(?P<port>\d{1,5}))?$#', $endpoint, $bracketed, PREG_UNMATCHED_AS_NULL) === 1) {
            return self::withPort(strtolower($bracketed['host']), $bracketed['port']);
        }

        // Bare host / host:port — the host charset itself rejects
        // whitespace, '/', '?', '#', '@', ':' and every other
        // non-canonical byte (so scheme prefixes, paths, queries,
        // fragments, and userinfo can never parse).
        if (preg_match('#^(?P<host>[A-Za-z0-9._-]+)(?::(?P<port>\d{1,5}))?$#', $endpoint, $plain, PREG_UNMATCHED_AS_NULL) === 1) {
            return self::withPort(strtolower($plain['host']), $plain['port']);
        }

        return null;
    }

    /**
     * Assemble the parsed target, validating the port range.
     *
     * @param string|null $port raw digits, or null (no port given)
     *
     * @return array{host: string, port: int|null}|null
     */
    private static function withPort(string $host, ?string $port): ?array
    {
        if ($port === null) {
            return ['host' => $host, 'port' => null];
        }

        $value = (int) $port;

        // 0 and 65536+ are not canonical connectable ports.
        if ($value < 1 || $value > 65535) {
            return null;
        }

        return ['host' => $host, 'port' => $value];
    }
}
