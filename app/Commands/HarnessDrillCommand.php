<?php

declare(strict_types=1);

namespace App\Commands;

use Closure;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Common\Harness\HarnessDrill;
use Common\Harness\HarnessDrillVerdict;
use Common\Harness\HarnessTargetIsolation;
use Common\Harness\HarnessTargetSnapshot;
use Modules\Asset\Config\AdapterSelection;
use Modules\Asset\Config\Services as AssetServices;
use Modules\Notification\Config\Services as NotificationServices;

/**
 * Local-integration harness drills (wave 4 Batch C): storage round-trip,
 * ClamAV EICAR+clean verdicts, SMTP probe send — executed through the
 * app's OWN configured adapter seams against the local harness
 * (MinIO/ClamAV/Mailpit per deploy/local-harness/docker-compose.yml and
 * docs/runbooks/LOCAL-INTEGRATION-HARNESS.md).
 *
 * Usage: start the harness, point the app environment at it with the
 * DOCUMENTED local targets (runbook §2: asset.storageAdapter=s3 +
 * asset.s3.endpoint=127.0.0.1:9100 + asset.s3.bucket=fontmarket-harness
 * + asset.s3.pathStyle=true + asset.s3.useHttp=true +
 * asset.scanner=clamd + asset.clamd.host=127.0.0.1 +
 * asset.clamd.port=3310 + email.SMTPHost=127.0.0.1 +
 * email.SMTPPort=1025 …), then:
 *
 *     spark harness:drill        — the smoke run over whatever posture is
 *                                  configured (PARTIAL honesty: a SKIP is
 *                                  "nothing configured to drill" and the
 *                                  summary never claims the full posture)
 *     spark harness:drill minio  — the full MinIO/ClamAV/Mailpit
 *                                  integration profile, gated fail-fast:
 *                                  s3 + clamd + SMTP must be configured
 *                                  BEFORE any drill executes, else
 *                                  NOT_CONFIGURED (exit 1)
 *
 * Target isolation (HARN-07): BEFORE any drill factory is invoked —
 * for BOTH invocations — HarnessTargetIsolation fail-closes the run
 * unless every configured target is the documented local harness
 * target (MinIO loopback:9100 path-style HTTP + the harness bucket,
 * clamd loopback:3310 TCP, Mailpit loopback:1025); an empty S3
 * endpoint (the AWS default), any remote host/port, and
 * CI_ENVIRONMENT=production (or unset — CodeIgniter boots production)
 * are TARGET_NOT_ISOLATED, exit 1, and NO drill executes: the local
 * harness never touches a remote or production target. There is no
 * acknowledgment bypass — real-provider smoke testing is a separate,
 * explicitly authorized surface, never this command.
 *
 * Exit-code contract (HARNESS-03 + HARN-06 + HARN-07 remediation;
 * decided in the pure HarnessDrillVerdict / HarnessTargetIsolation
 * mappers — the command delegates):
 *   0 — no drill failed (PASSED: all drills green, or PARTIAL: skips
 *       only — never counts as the full posture);
 *   1 — any drill FAILED, the requested profile is NOT_CONFIGURED, or
 *       the configured targets are not the isolated local harness
 *       targets (TARGET_NOT_ISOLATED).
 * Fail-closed: a FAIL is never a zero; a SKIP is never a failure.
 * This command drills OPERATIONAL readiness only — it decides no
 * business policy (AGENT-RULES TBD protection) and its probe data is
 * operational test data.
 */
final class HarnessDrillCommand extends BaseCommand
{
    protected $group = 'Harness';

    protected $name = 'harness:drill';

    protected $description = 'Local-integration harness drills (MinIO/ClamAV/Mailpit): storage round-trip, ClamAV EICAR+clean verdicts, SMTP probe send.';

    /** @var list<string> */
    protected $usage = [
        'spark harness:drill',
        'spark harness:drill minio',
    ];

    /**
     * Drill factory seam (HARN-06): the command-level tests inject a
     * known drill here; null (production) builds the drill over the real
     * configured adapter services.
     *
     * @var Closure(): HarnessDrill|null
     */
    public ?Closure $drillFactory = null;

    /**
     * @param list<string> $params positional: [0] = optional integration profile ('minio')
     */
    public function run(array $params): int
    {
        $profile = strtolower(trim((string) ($params[0] ?? '')));

        $gate = HarnessDrillVerdict::postureGate(
            $profile,
            AdapterSelection::storageSelection(),
            AdapterSelection::scannerSelection(),
            self::smtpConfiguredFromEnvironment(),
        );

        if ($gate !== null) {
            CLI::write($gate->summary, 'red');

            return $gate->exitCode;
        }

        // HARN-07: fail-closed local-target isolation, BEFORE any drill
        // factory is invoked — the drills may only ever execute against
        // the documented local harness targets (no remote/production
        // target may be touched, both profiles, no bypass).
        $isolation = HarnessTargetIsolation::gate($profile, HarnessTargetSnapshot::fromEnvironment());

        if ($isolation !== null) {
            CLI::write($isolation->summary, 'red');

            return $isolation->exitCode;
        }

        $drill = ($this->drillFactory ?? $this->defaultDrillFactory())();

        $report = $drill->drill();

        foreach ($report as $drillName => $outcome) {
            $status = $outcome['status'];
            $color  = match ($status) {
                'PASS' => 'green',
                'SKIP' => 'dark_gray',
                default => 'red',
            };

            CLI::write(sprintf('[%-6s] %-8s %s', $status, $drillName, $outcome['detail']), $color);
        }

        $verdict = HarnessDrillVerdict::resolve($report);

        CLI::write($verdict->summary, match ($verdict->verdict) {
            HarnessDrillVerdict::PASSED => 'green',
            HarnessDrillVerdict::PARTIAL => 'dark_gray',
            default => 'red',
        });

        return $verdict->exitCode;
    }

    /**
     * @return Closure(): HarnessDrill the production factory over the
     *                            app's configured adapter seams
     */
    private function defaultDrillFactory(): Closure
    {
        return static fn (): HarnessDrill => new HarnessDrill(
            AssetServices::storageAdapter(false),
            AssetServices::assetScanner(false),
            AdapterSelection::scannerSelection(),
            NotificationServices::emailSender(),
            // The mail drill's own skip decision must key on the SAME
            // SMTP posture the profile gate asserts.
            self::smtpConfiguredFromEnvironment(),
        );
    }

    /** Raw SMTP posture: the mail drill's skip decision (the same fact the profile gate asserts). */
    private static function smtpConfiguredFromEnvironment(): bool
    {
        $host = $_ENV['email.SMTPHost'] ?? $_SERVER['email.SMTPHost'] ?? getenv('email.SMTPHost');

        return is_string($host) && trim($host) !== '';
    }
}
