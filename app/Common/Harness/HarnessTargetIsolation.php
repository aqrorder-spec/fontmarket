<?php

declare(strict_types=1);

namespace Common\Harness;

/**
 * HARN-07: the fail-closed LOCAL-TARGET isolation gate for the harness
 * drills. `postureGate` (HARN-03) proved the SELECTION labels
 * (s3/clamd/SMTP non-empty); this gate proves the TARGET IDENTITY —
 * the drills may only ever execute against the DOCUMENTED local
 * harness services (runbook §1/§2 + deploy/local-harness compose):
 *
 *   S3     endpoint loopback:9100, path-style, plain HTTP, bucket
 *          exactly `fontmarket-harness` — an EMPTY endpoint is the
 *          adapter's AWS `s3.<region>.amazonaws.com` default and is
 *          REMOTE, therefore denied;
 *   clamd  TCP loopback:3310 (the documented harness target; an empty
 *          host is unix-socket mode, a different, undocumented target
 *          — denied; an empty port with a host set resolves to the
 *          scanner's own 3310 default and passes);
 *   SMTP   loopback:1025 (Mailpit) — an empty port resolves to
 *          Config\Email's 587 default, a production relay posture —
 *          denied; an empty host is a SKIP (no mail target), never a
 *          violation;
 *   env    CI_ENVIRONMENT may not be `production` — and an UNSET
 *          value boots production per the spark entry's documented
 *          precedence, so unset is denied too.
 *
 * The gate is uniform across the default smoke run and the `minio`
 * profile: a smoke run configured against remote S3/clamd/SMTP
 * performs the same real PUT/GET/DELETE, INSTREAM scan, and SMTP send,
 * so "no remote/production target may be touched" cannot be a
 * `minio`-only control. It runs AFTER postureGate and BEFORE any drill
 * factory is invoked; a denial is TARGET_NOT_ISOLATED, exit 1, and the
 * drills (and the factory) never execute. There is deliberately NO
 * acknowledgment bypass here: real-provider smoke testing is a
 * separate, explicitly authorized surface, never this command
 * (the HARN-07 re-audit safety contract).
 *
 * Pure and unit-tested (the ReconcileRefundsExitCode convention); the
 * command delegates in one call. No business policy is decided
 * (AGENT-RULES TBD protection) — this is operational target safety
 * only.
 */
final class HarnessTargetIsolation
{
    /** Documented loopback hosts (IPv4 loopback, the name, IPv6 loopback). */
    private const LOOPBACK_HOSTS = ['127.0.0.1', 'localhost', '::1'];

    private const MINIO_S3_PORT = 9100;

    private const HARNESS_BUCKET = 'fontmarket-harness';

    private const CLAMD_PORT = 3310;

    private const MAILPIT_SMTP_PORT = 1025;

    private function __construct()
    {
    }

    /**
     * The gate: null = every configured target is the documented local
     * harness target (or nothing is configured — a SKIP has no target);
     * non-null = a TARGET_NOT_ISOLATED denial, exit 1, no drill factory
     * may be invoked. Every violation is named at once (the postureGate
     * convention: the operator sees the whole list, not the first).
     */
    public static function gate(string $profile, HarnessTargetSnapshot $targets): ?HarnessDrillVerdict
    {
        $violations = array_merge(
            self::environmentViolations($targets),
            self::storageTargetViolations($targets),
            self::clamdTargetViolations($targets),
            self::smtpTargetViolations($targets),
        );

        if ($violations === []) {
            return null;
        }

        return HarnessDrillVerdict::denial(
            HarnessDrillVerdict::TARGET_NOT_ISOLATED,
            sprintf(
                'harness:drill%s target isolation FAILED: %s — the drills only ever execute against the documented local harness targets (MinIO 127.0.0.1:%d path-style HTTP + bucket %s; clamd 127.0.0.1:%d; Mailpit 127.0.0.1:%d). No drill was executed and no remote/production target was touched (fail-closed; CI_ENVIRONMENT=production is always rejected).',
                $profile === '' ? '' : ' profile "' . $profile . '"',
                implode('; ', $violations),
                self::MINIO_S3_PORT,
                self::HARNESS_BUCKET,
                self::CLAMD_PORT,
                self::MAILPIT_SMTP_PORT,
            ),
        );
    }

    /**
     * The environment dimension: a local harness never drills a
     * production environment — and an UNSET CI_ENVIRONMENT boots
     * production (the spark entry's documented precedence), so unset
     * is production.
     *
     * @return list<string>
     */
    private static function environmentViolations(HarnessTargetSnapshot $targets): array
    {
        $environment = strtolower(trim($targets->ciEnvironment));

        if ($environment === '' || $environment === 'production') {
            return [
                $environment === ''
                    ? 'CI_ENVIRONMENT is unset — CodeIgniter boots production by default; the local harness refuses to drill'
                    : 'CI_ENVIRONMENT=production — the local harness never drills a production environment',
            ];
        }

        return [];
    }

    /**
     * The storage dimension: a `local` selection targets the machine's
     * own filesystem (inherently local — no endpoint to judge); an
     * `s3` selection is judged on the SigV4 adapter's EFFECTIVE target:
     * endpoint host/port, addressing style, scheme, and bucket.
     *
     * @return list<string>
     */
    private static function storageTargetViolations(HarnessTargetSnapshot $targets): array
    {
        if ($targets->storageSelection !== 's3') {
            return [];
        }

        $violations = [];

        if (trim($targets->s3Endpoint) === '') {
            $violations[] = 'asset.s3.endpoint is empty — S3SigV4Adapter falls back to the AWS s3.<region>.amazonaws.com default: a REMOTE target';
        } else {
            $target = self::parseHostPort($targets->s3Endpoint);

            if ($target === null) {
                $violations[] = sprintf('asset.s3.endpoint "%s" is not a parseable host:port target', $targets->s3Endpoint);
            } else {
                if (! in_array($target['host'], self::LOOPBACK_HOSTS, true)) {
                    $violations[] = sprintf('asset.s3.endpoint "%s" is not a loopback host (the local harness MinIO is 127.0.0.1:%d)', $targets->s3Endpoint, self::MINIO_S3_PORT);
                }

                if ($target['port'] !== self::MINIO_S3_PORT) {
                    $violations[] = sprintf('asset.s3.endpoint port %s is not the harness MinIO port %d', $target['port'] === null ? '(none)' : (string) $target['port'], self::MINIO_S3_PORT);
                }
            }
        }

        if (! $targets->s3PathStyle) {
            $violations[] = 'asset.s3.pathStyle must be true — the local harness MinIO target is path-style';
        }

        if (! $targets->s3Http) {
            $violations[] = 'asset.s3.useHttp must be true — the local harness MinIO speaks plain HTTP (useHttp unset defaults to HTTPS)';
        }

        if (strtolower(trim($targets->s3Bucket)) !== self::HARNESS_BUCKET) {
            $violations[] = sprintf('asset.s3.bucket "%s" is not the harness bucket "%s"', $targets->s3Bucket, self::HARNESS_BUCKET);
        }

        return $violations;
    }

    /**
     * The scanner dimension: `noop` has no target (a SKIP); a `clamd`
     * selection must be the documented TCP harness target.
     *
     * @return list<string>
     */
    private static function clamdTargetViolations(HarnessTargetSnapshot $targets): array
    {
        if ($targets->scannerSelection !== 'clamd') {
            return [];
        }

        $violations = [];
        $host       = strtolower(trim($targets->clamdHost));

        if ($host === '') {
            $violations[] = 'asset.clamd.host is empty (unix-socket mode) — the documented harness clamd is the TCP target 127.0.0.1:3310; set the host explicitly';
        } elseif (! in_array($host, self::LOOPBACK_HOSTS, true)) {
            $violations[] = sprintf('asset.clamd.host "%s" is not a loopback host (the local harness clamd is 127.0.0.1)', $targets->clamdHost);
        }

        // Mirror ClamdAssetScanner::fromEnvironment: an empty port with
        // a host set resolves to the scanner's own 3310 default.
        $effectivePort = trim($targets->clamdPort) !== '' ? (int) $targets->clamdPort : self::CLAMD_PORT;

        if ($effectivePort !== self::CLAMD_PORT) {
            $violations[] = sprintf('asset.clamd.port "%s" is not the harness clamd port %d', $targets->clamdPort, self::CLAMD_PORT);
        }

        return $violations;
    }

    /**
     * The mail dimension: an empty SMTP host is the log driver (a SKIP,
     * no target, no violation); a configured relay must be the local
     * Mailpit — an empty port resolves to Config\Email's 587 default,
     * which is a production relay posture, never the catch-all.
     *
     * @return list<string>
     */
    private static function smtpTargetViolations(HarnessTargetSnapshot $targets): array
    {
        if (trim($targets->smtpHost) === '') {
            return [];
        }

        $violations = [];
        $host       = strtolower(trim($targets->smtpHost));

        if (! in_array($host, self::LOOPBACK_HOSTS, true)) {
            $violations[] = sprintf('email.SMTPHost "%s" is not a loopback host — the harness mail relay is the local Mailpit (127.0.0.1)', $targets->smtpHost);
        }

        $port = trim($targets->smtpPort);

        if ($port === '' || (int) $port !== self::MAILPIT_SMTP_PORT) {
            $violations[] = $port === ''
                ? 'email.SMTPPort is unset — Config\Email defaults to 587 (a production relay posture); the harness Mailpit listens on 1025'
                : sprintf('email.SMTPPort "%s" is not the Mailpit port %d', $port, self::MAILPIT_SMTP_PORT);
        }

        return $violations;
    }

    /**
     * Tolerant host:port parse of a drill endpoint: an explicit scheme
     * prefix (and any path/query fragment) is stripped so the target
     * IDENTITY is still judged on the host and port — a scheme-prefixed
     * REMOTE endpoint can never be waved through as unparseable. IPv6
     * bracket form ([::1]:9100) is understood.
     *
     * @return array{host: string, port: int|null}|null
     */
    private static function parseHostPort(string $endpoint): ?array
    {
        $value = trim($endpoint);

        if ($value === '') {
            return null;
        }

        if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $value, $scheme) === 1) {
            $value = substr($value, strlen($scheme[0]));
        }

        $value = (string) (preg_split('#[/?\s]#', $value)[0] ?? '');

        if ($value === '') {
            return null;
        }

        if (preg_match('#^\[(?P<host>[^\]]+)\](?::(?P<port>\d+))?$#', $value, $bracketed, PREG_UNMATCHED_AS_NULL) === 1) {
            return [
                'host' => strtolower($bracketed['host']),
                // PREG_UNMATCHED_AS_NULL: an unmatched optional group is NULL,
                // never a silently-absent key (the CI-feedback lesson — an
                // absent 'port' key was a runtime warning/ErrorException)
                'port' => $bracketed['port'] === null ? null : (int) $bracketed['port'],
            ];
        }

        if (preg_match('#^(?P<host>[^\s:/]+)(?::(?P<port>\d+))?$#', $value, $plain, PREG_UNMATCHED_AS_NULL) === 1) {
            return [
                'host' => strtolower($plain['host']),
                'port' => $plain['port'] === null ? null : (int) $plain['port'],
            ];
        }

        return null;
    }
}
