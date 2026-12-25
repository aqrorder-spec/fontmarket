<?php

declare(strict_types=1);

namespace Common\Harness;

use Modules\Asset\Config\AdapterSelection;

/**
 * The EFFECTIVE harness-target facts (HARN-07): what the drill's
 * configured adapters would actually TALK TO. `postureGate` (HARN-03)
 * judges SELECTION labels ('s3' / 'clamd' / SMTP non-empty); this
 * snapshot carries the TARGET IDENTITY dimension the isolation gate
 * judges — endpoint, bucket, addressing, host, port — plus the CI
 * environment. One snapshot, read once, before any drill factory is
 * invoked, so the gate and the drill decisions can never drift apart.
 *
 * Values are raw strings exactly as the environment resolves them
 * (superglobals first, then the process environment — the repo's
 * Boot/AdapterSelection precedence); booleans are parsed with the S3
 * adapter's own tolerant `boolish` semantics so the gate sees the same
 * `asset.s3.pathStyle` / `asset.s3.useHttp` the adapter would. The
 * documented local-harness values live in
 * docs/runbooks/LOCAL-INTEGRATION-HARNESS.md §1/§2 and
 * deploy/local-harness/docker-compose.yml (MinIO 127.0.0.1:9100 +
 * bucket `fontmarket-harness` path-style over HTTP; clamd 127.0.0.1:3310
 * TCP; Mailpit 127.0.0.1:1025).
 *
 * Pure data: no I/O, no decisions (those live in
 * HarnessTargetIsolation, the ReconcileRefundsExitCode convention of
 * tested-layer contract + thin Presentation shell).
 */
final class HarnessTargetSnapshot
{
    public function __construct(
        /** CI_ENVIRONMENT as resolved ('' = unset — CodeIgniter boots production by default). */
        public readonly string $ciEnvironment,
        /** AdapterSelection::storageSelection() ('local'|'s3'). */
        public readonly string $storageSelection,
        /** AdapterSelection::scannerSelection() ('noop'|'clamd'). */
        public readonly string $scannerSelection,
        /** email.SMTPHost ('' = the log driver / nothing to drill). */
        public readonly string $smtpHost,
        /** email.SMTPPort as raw ('' = Config\Email's 587 default applies). */
        public readonly string $smtpPort,
        /** asset.s3.endpoint ('' = the adapter's AWS s3.<region>.amazonaws.com default). */
        public readonly string $s3Endpoint,
        /** asset.s3.bucket. */
        public readonly string $s3Bucket,
        /** asset.s3.pathStyle parsed with the adapter's boolish semantics. */
        public readonly bool $s3PathStyle,
        /** asset.s3.useHttp parsed with the adapter's boolish semantics (false = HTTPS). */
        public readonly bool $s3Http,
        /** asset.clamd.host ('' = unix-socket mode). */
        public readonly string $clamdHost,
        /** asset.clamd.port as raw ('' = the scanner's 3310 default when a host is set). */
        public readonly string $clamdPort,
    ) {
    }

    /**
     * The production snapshot: raw environment reads, once, before any
     * drill factory is invoked.
     */
    public static function fromEnvironment(): self
    {
        return new self(
            ciEnvironment: self::raw('CI_ENVIRONMENT'),
            storageSelection: AdapterSelection::storageSelection(),
            scannerSelection: AdapterSelection::scannerSelection(),
            smtpHost: self::raw('email.SMTPHost'),
            smtpPort: self::raw('email.SMTPPort'),
            s3Endpoint: self::raw('asset.s3.endpoint'),
            s3Bucket: self::raw('asset.s3.bucket'),
            s3PathStyle: self::boolish(self::raw('asset.s3.pathStyle')),
            s3Http: self::boolish(self::raw('asset.s3.useHttp')),
            clamdHost: self::raw('asset.clamd.host'),
            clamdPort: self::raw('asset.clamd.port'),
        );
    }

    /**
     * Raw environment resolution mirroring the repo's Boot /
     * AdapterSelection precedence: DotEnv-filled superglobals first,
     * then the process environment.
     */
    private static function raw(string $key): string
    {
        $value = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);

        if ($value === false || $value === null) {
            return '';
        }

        return trim((string) $value);
    }

    /** The S3 adapter's tolerant boolean parse (mirrors S3SigV4Adapter::boolish). */
    private static function boolish(string $value): bool
    {
        $normalized = strtolower(trim($value));

        return $normalized === '1' || $normalized === 'true' || $normalized === 'yes' || $normalized === 'on';
    }
}
