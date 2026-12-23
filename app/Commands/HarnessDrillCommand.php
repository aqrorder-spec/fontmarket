<?php

declare(strict_types=1);

namespace App\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Common\Harness\HarnessDrill;
use Modules\Asset\Config\AdapterSelection;
use Modules\Asset\Config\Services as AssetServices;
use Modules\Notification\Config\Services as NotificationServices;
use RuntimeException;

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
 *     spark harness:drill
 *
 * Exit semantics (fail-closed): any FAIL throws (non-zero exit); a SKIP
 * is honest "nothing configured to drill" and never counts as success
 * or failure. This command drills OPERATIONAL readiness only — it
 * decides no business policy (AGENT-RULES TBD protection) and its probe
 * data is operational test data.
 */
final class HarnessDrillCommand extends BaseCommand
{
    protected $group       = 'Harness';

    protected $name        = 'harness:drill';

    protected $description = 'Local-integration harness drills (MinIO/ClamAV/Mailpit): storage round-trip, ClamAV EICAR+clean verdicts, SMTP probe send.';

    /** @var list<string> */
    protected $usage = [
        'spark harness:drill',
    ];

    public function run(array $params): void
    {
        $report = (new HarnessDrill(
            AssetServices::storageAdapter(false),
            AssetServices::assetScanner(false),
            AdapterSelection::scannerSelection(),
            NotificationServices::emailSender(),
            $this->smtpConfigured(),
        ))->drill();

        $failures = 0;

        foreach ($report as $drill => $outcome) {
            $status = $outcome['status'];
            $color  = match ($status) {
                'PASS' => 'green',
                'SKIP' => 'dark_gray',
                default => 'red',
            };

            CLI::write(sprintf('[%-6s] %-8s %s', $status, $drill, $outcome['detail']), $color);

            if ($status === 'FAIL') {
                $failures++;
            }
        }

        if ($failures > 0) {
            throw new RuntimeException(sprintf(
                'harness:drill FAILED — %d drill(s) failed. The configured integration posture is NOT ready (see the FAIL lines above).',
                $failures,
            ));
        }

        CLI::write('harness:drill PASSED — every configured drill is green (SKIP = nothing configured to drill).', 'green');
    }

    /** Raw SMTP posture (skip decision for the mail drill). */
    private function smtpConfigured(): bool
    {
        $host = $_ENV['email.SMTPHost'] ?? $_SERVER['email.SMTPHost'] ?? getenv('email.SMTPHost');

        return is_string($host) && trim($host) !== '';
    }
}
