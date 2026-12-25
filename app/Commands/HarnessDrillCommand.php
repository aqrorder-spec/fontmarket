<?php

declare(strict_types=1);

namespace App\Commands;

use Closure;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Common\Harness\HarnessDrill;
use Common\Harness\HarnessDrillVerdict;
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
 * Usage: start the harness, point the app environment at it
 * (asset.storageAdapter=s3 + asset.s3.endpoint=http://127.0.0.1:9100
 * + asset.scanner=clamd + asset.clamd.host=127.0.0.1 + email.SMTPHost=
 * 127.0.0.1 + email.SMTPPort=1025 …), then:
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
 * Exit-code contract (HARNESS-03 + HARN-06 remediation; decided in the
 * pure HarnessDrillVerdict mapper — the command delegates):
 *   0 — no drill failed (PASSED: all drills green, or PARTIAL: skips
 *       only — never counts as the full posture);
 *   1 — any drill FAILED, or the requested profile is NOT_CONFIGURED.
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
