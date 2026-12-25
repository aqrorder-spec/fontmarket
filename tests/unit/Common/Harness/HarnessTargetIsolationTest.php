<?php

declare(strict_types=1);

namespace Tests\Unit\Common\Harness;

use Common\Harness\HarnessDrillVerdict;
use Common\Harness\HarnessTargetIsolation;
use Common\Harness\HarnessTargetSnapshot;
use Tests\Support\TestCase;

/**
 * HARN-07 lanes: the fail-closed LOCAL-TARGET isolation gate for the
 * harness drills. postureGate (HARN-03) proved the selection LABELS;
 * these lanes prove the TARGET IDENTITY — the drills may only ever
 * execute against the documented local harness services (MinIO
 * loopback:9100 path-style HTTP + bucket `fontmarket-harness`, clamd
 * loopback:3310 TCP, Mailpit loopback:1025), and a production (or
 * unset-boots-production) environment never drills at all.
 *
 * The re-audit's prohibited-target lanes are all here: AWS default
 * endpoint, arbitrary remote S3 endpoint, production SMTP relay,
 * remote clamd, wrong bucket, production environment — each denied
 * with TARGET_NOT_ISOLATED exit 1; the documented local configuration
 * is the only positive.
 *
 * @covers HARN-07 (docs/audit/HARNESS/HARNESS-AUDIT.md §9; re-audit
 *         FIN-CP02-HARNESS-REAUDIT-2026-12-26 §4)
 */
final class HarnessTargetIsolationTest extends TestCase
{
    // ----------------------------------------------------------------
    // Positive: the documented local harness targets
    // ----------------------------------------------------------------

    public function testTheDocumentedLocalTargetsPassTheGateForTheMinioProfile(): void
    {
        self::assertNull(HarnessTargetIsolation::gate('minio', $this->snapshot()));
    }

    public function testTheDocumentedLocalTargetsPassTheGateForTheDefaultSmokeProfile(): void
    {
        self::assertNull(HarnessTargetIsolation::gate('', $this->snapshot()));
    }

    /** The default dev posture (local FS, noop scanner, log mail) has no remote target — it passes. */
    public function testTheDefaultLocalPosturePassesIsolation(): void
    {
        self::assertNull(HarnessTargetIsolation::gate('', $this->snapshot(
            storage: 'local',
            scanner: 'noop',
            smtpHost: '',
        )));
    }

    /** The documented loopback aliases (localhost, ::1) are local by definition. */
    public function testLoopbackAliasesAreAccepted(): void
    {
        self::assertNull(HarnessTargetIsolation::gate('minio', $this->snapshot(
            s3Endpoint: 'localhost:9100',
            clamdHost: 'localhost',
            smtpHost: 'localhost',
        )));

        self::assertNull(HarnessTargetIsolation::gate('minio', $this->snapshot(
            s3Endpoint: '[::1]:9100',
            clamdHost: '::1',
            smtpHost: 'LOCALHOST', // host comparison is case-insensitive
        )));
    }

    /** ClamdAssetScanner resolves an empty port (host set) to its own 3310 default — the documented target. */
    public function testAnUnsetClamdPortResolvesToTheScannerDefaultAndPasses(): void
    {
        self::assertNull(HarnessTargetIsolation::gate('minio', $this->snapshot(clamdPort: '')));
    }

    public function testDevelopmentAndTestingEnvironmentsAreAccepted(): void
    {
        self::assertNull(HarnessTargetIsolation::gate('minio', $this->snapshot(ciEnvironment: 'development')));
        self::assertNull(HarnessTargetIsolation::gate('', $this->snapshot(ciEnvironment: 'testing')));
    }

    // ----------------------------------------------------------------
    // HARN-08: the endpoint is judged through the ADAPTER'S canonical
    // bare host[:port] contract (S3Endpoint) — the gate must see the
    // EXACT value the transport consumes, never a normalized
    // reinterpretation.
    // ----------------------------------------------------------------

    /**
     * The HARN-08 lane, REVERSED from the HARN-07 batch: a
     * scheme-prefixed endpoint is NOT the adapter's effective host (the
     * adapter prefixes its own scheme onto the raw string — the URL
     * host would become the SCHEME token "http", never the loopback).
     * Denied, TARGET_NOT_ISOLATED.
     */
    public function testASchemePrefixedLocalEndpointIsDenied(): void
    {
        foreach (['http://127.0.0.1:9100', 'https://127.0.0.1:9100'] as $endpoint) {
            $gate = HarnessTargetIsolation::gate('minio', $this->snapshot(s3Endpoint: $endpoint));

            $this->assertDenial($gate);
            self::assertStringContainsString('canonical bare host[:port]', $gate->summary);
            self::assertStringContainsString($endpoint, $gate->summary);
        }
    }

    /** Every non-canonical form (path/query/fragment/userinfo/whitespace) is denied. */
    public function testNonCanonicalEndpointFormsAreDenied(): void
    {
        foreach ([
            '127.0.0.1:9100/path',
            '127.0.0.1:9100?query=1',
            '127.0.0.1:9100#fragment',
            'user:pass@127.0.0.1:9100',
            'http://user:pass@127.0.0.1:9100',
            '127.0.0.1 :9100',
        ] as $endpoint) {
            $gate = HarnessTargetIsolation::gate('minio', $this->snapshot(s3Endpoint: $endpoint));

            $this->assertDenial($gate);
            self::assertStringContainsString('canonical bare host[:port]', $gate->summary);
        }
    }

    // ----------------------------------------------------------------
    // Negative: S3 target identity
    // ----------------------------------------------------------------

    /** The re-audit's primary lane: an EMPTY endpoint means the adapter's AWS s3.<region>.amazonaws.com default. */
    public function testAnEmptyS3EndpointTargetsAwsAndIsDenied(): void
    {
        $gate = HarnessTargetIsolation::gate('minio', $this->snapshot(s3Endpoint: ''));

        $this->assertDenial($gate);
        self::assertStringContainsString('AWS', $gate->summary);
        self::assertStringContainsString('asset.s3.endpoint', $gate->summary);
    }

    public function testARemoteS3EndpointIsDenied(): void
    {
        foreach (['s3.eu-west-1.amazonaws.com', '10.0.0.5:9100', 'minio.internal.corp:9100'] as $endpoint) {
            $gate = HarnessTargetIsolation::gate('minio', $this->snapshot(s3Endpoint: $endpoint));

            $this->assertDenial($gate);
            self::assertStringContainsString('not a loopback host', $gate->summary);
        }
    }

    /** A scheme-prefixed REMOTE endpoint can never be waved through as unparseable. */
    public function testASchemePrefixedRemoteEndpointIsDenied(): void
    {
        $gate = HarnessTargetIsolation::gate('minio', $this->snapshot(
            s3Endpoint: 'https://s3.amazonaws.com',
        ));

        $this->assertDenial($gate);
    }

    public function testAWrongEndpointPortIsDenied(): void
    {
        $gate = HarnessTargetIsolation::gate('minio', $this->snapshot(s3Endpoint: '127.0.0.1:9443'));

        $this->assertDenial($gate);
        self::assertStringContainsString('9100', $gate->summary);
    }

    public function testHttpsWithinTheEndpointIsDenied(): void
    {
        $gate = HarnessTargetIsolation::gate('minio', $this->snapshot(s3Http: false));

        $this->assertDenial($gate);
        self::assertStringContainsString('asset.s3.useHttp', $gate->summary);
    }

    public function testVirtualHostStyleAddressingIsDenied(): void
    {
        $gate = HarnessTargetIsolation::gate('minio', $this->snapshot(s3PathStyle: false));

        $this->assertDenial($gate);
        self::assertStringContainsString('asset.s3.pathStyle', $gate->summary);
    }

    public function testAWrongBucketIsDenied(): void
    {
        $gate = HarnessTargetIsolation::gate('minio', $this->snapshot(s3Bucket: 'fontmarket-prod'));

        $this->assertDenial($gate);
        self::assertStringContainsString('fontmarket-harness', $gate->summary);
    }

    // ----------------------------------------------------------------
    // Negative: clamd target identity
    // ----------------------------------------------------------------

    public function testARemoteClamdHostIsDenied(): void
    {
        $gate = HarnessTargetIsolation::gate('minio', $this->snapshot(clamdHost: 'clamd.internal.example'));

        $this->assertDenial($gate);
        self::assertStringContainsString('asset.clamd.host', $gate->summary);
    }

    public function testAWrongClamdPortIsDenied(): void
    {
        $gate = HarnessTargetIsolation::gate('minio', $this->snapshot(clamdPort: '3311'));

        $this->assertDenial($gate);
        self::assertStringContainsString('asset.clamd.port', $gate->summary);
    }

    /** Unix-socket mode is a different, undocumented target — the harness clamd is the TCP target 127.0.0.1:3310. */
    public function testUnixSocketClamdModeIsDenied(): void
    {
        $gate = HarnessTargetIsolation::gate('minio', $this->snapshot(clamdHost: ''));

        $this->assertDenial($gate);
        self::assertStringContainsString('unix-socket', $gate->summary);
    }

    // ----------------------------------------------------------------
    // Negative: SMTP target identity
    // ----------------------------------------------------------------

    public function testARemoteSmtpRelayIsDenied(): void
    {
        $gate = HarnessTargetIsolation::gate('minio', $this->snapshot(
            smtpHost: 'smtp.sendgrid.net',
            smtpPort: '587',
        ));

        $this->assertDenial($gate);
        self::assertStringContainsString('Mailpit', $gate->summary);
        self::assertStringContainsString('email.SMTPHost', $gate->summary);
    }

    public function testAWrongSmtpPortIsDenied(): void
    {
        $gate = HarnessTargetIsolation::gate('minio', $this->snapshot(smtpPort: '587'));

        $this->assertDenial($gate);
        self::assertStringContainsString('1025', $gate->summary);
    }

    /** An UNSET SMTP port resolves to Config\Email's 587 default — a production relay posture, not the catch-all. */
    public function testAnUnsetSmtpPortDefaultsToTheProductionRelayPostureAndIsDenied(): void
    {
        $gate = HarnessTargetIsolation::gate('minio', $this->snapshot(smtpPort: ''));

        $this->assertDenial($gate);
        self::assertStringContainsString('587', $gate->summary);
        self::assertStringContainsString('email.SMTPPort', $gate->summary);
    }

    // ----------------------------------------------------------------
    // Negative: environment isolation (both profiles)
    // ----------------------------------------------------------------

    public function testTheProductionEnvironmentIsDeniedForBothProfiles(): void
    {
        foreach (['production', 'PRODUCTION', ' Production '] as $environment) {
            $gate = HarnessTargetIsolation::gate('minio', $this->snapshot(ciEnvironment: $environment));

            $this->assertDenial($gate);
            self::assertStringContainsString('CI_ENVIRONMENT=production', $gate->summary);

            self::assertNotNull(HarnessTargetIsolation::gate('', $this->snapshot(ciEnvironment: $environment)));
        }
    }

    /** The spark entry boots production when CI_ENVIRONMENT is unset — unset is production. */
    public function testAnUnsetEnvironmentBootsProductionAndIsDenied(): void
    {
        $gate = HarnessTargetIsolation::gate('minio', $this->snapshot(ciEnvironment: ''));

        $this->assertDenial($gate);
        self::assertStringContainsString('unset', $gate->summary);
    }

    // ----------------------------------------------------------------
    // Negative: the DEFAULT smoke profile is isolated too (uniform gate)
    // ----------------------------------------------------------------

    public function testTheDefaultSmokeProfileIsDeniedWhenS3PointsAtARemoteTarget(): void
    {
        $gate = HarnessTargetIsolation::gate('', $this->snapshot(
            s3Endpoint: 's3.eu-west-1.amazonaws.com',
            scanner: 'noop',
            smtpHost: '',
        ));

        $this->assertDenial($gate);
    }

    public function testTheDefaultSmokeProfileIsDeniedWhenTheSmtpRelayIsRemote(): void
    {
        $gate = HarnessTargetIsolation::gate('', $this->snapshot(
            storage: 'local',
            scanner: 'noop',
            smtpHost: 'smtp.corp.example',
            smtpPort: '25',
        ));

        $this->assertDenial($gate);
        self::assertStringContainsString('email.SMTPHost', $gate->summary);
    }

    public function testTheDefaultSmokeProfileIsDeniedWhenClamdIsRemote(): void
    {
        $gate = HarnessTargetIsolation::gate('', $this->snapshot(
            storage: 'local',
            scanner: 'clamd',
            clamdHost: 'clamd.internal.example',
            smtpHost: '',
        ));

        $this->assertDenial($gate);
        self::assertStringContainsString('asset.clamd.host', $gate->summary);
    }

    // ----------------------------------------------------------------
    // Denial honesty: the whole list, the fail-closed contract
    // ----------------------------------------------------------------

    /** The postureGate convention: every violation is named at once, not just the first. */
    public function testEveryViolationIsNamedAtOnce(): void
    {
        $gate = HarnessTargetIsolation::gate('minio', $this->snapshot(
            ciEnvironment: 'production',
            s3Endpoint: 's3.eu-west-1.amazonaws.com',
            s3Bucket: 'fontmarket-prod',
            clamdHost: 'clamd.internal.example',
            smtpHost: 'smtp.sendgrid.net',
            smtpPort: '587',
        ));

        $this->assertDenial($gate);
        self::assertStringContainsString('CI_ENVIRONMENT=production', $gate->summary);
        self::assertStringContainsString('asset.s3.endpoint', $gate->summary);
        self::assertStringContainsString('asset.s3.bucket', $gate->summary);
        self::assertStringContainsString('asset.clamd.host', $gate->summary);
        self::assertStringContainsString('email.SMTPHost', $gate->summary);
        self::assertStringContainsString('email.SMTPPort', $gate->summary);
    }

    public function testTheDenialSummaryStatesTheFailClosedContract(): void
    {
        $gate = HarnessTargetIsolation::gate('minio', $this->snapshot(s3Bucket: 'wrong'));

        $this->assertDenial($gate);
        self::assertStringContainsString('profile "minio"', $gate->summary);
        self::assertStringContainsString('No drill was executed', $gate->summary);
        self::assertStringContainsString('fail-closed', $gate->summary);
        self::assertStringContainsString('127.0.0.1:9100', $gate->summary);
        self::assertStringContainsString('127.0.0.1:3310', $gate->summary);
        self::assertStringContainsString('127.0.0.1:1025', $gate->summary);
    }

    // ----------------------------------------------------------------
    // Harness
    // ----------------------------------------------------------------

    private function assertDenial(HarnessDrillVerdict $gate): void
    {
        self::assertNotNull($gate);
        self::assertSame(HarnessDrillVerdict::TARGET_NOT_ISOLATED, $gate->verdict);
        self::assertSame(1, $gate->exitCode);
    }

    /**
     * A snapshot with the DOCUMENTED local harness targets by default
     * (runbook §2); every lane overrides exactly the dimension under
     * test.
     */
    private function snapshot(
        string $ciEnvironment = 'testing',
        string $storage = 's3',
        string $scanner = 'clamd',
        string $smtpHost = '127.0.0.1',
        string $smtpPort = '1025',
        string $s3Endpoint = '127.0.0.1:9100',
        string $s3Bucket = 'fontmarket-harness',
        bool $s3PathStyle = true,
        bool $s3Http = true,
        string $clamdHost = '127.0.0.1',
        string $clamdPort = '3310',
    ): HarnessTargetSnapshot {
        return new HarnessTargetSnapshot(
            ciEnvironment: $ciEnvironment,
            storageSelection: $storage,
            scannerSelection: $scanner,
            smtpHost: $smtpHost,
            smtpPort: $smtpPort,
            s3Endpoint: $s3Endpoint,
            s3Bucket: $s3Bucket,
            s3PathStyle: $s3PathStyle,
            s3Http: $s3Http,
            clamdHost: $clamdHost,
            clamdPort: $clamdPort,
        );
    }
}
