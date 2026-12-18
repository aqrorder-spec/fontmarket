<?php

declare(strict_types=1);

namespace Modules\Analytics\Presentation\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Modules\Analytics\Application\Commands\PruneAnalytics;
use Modules\Analytics\Config\AnalyticsRules;
use Modules\Analytics\Config\Services;

/**
 * Spark command: retention:prune-analytics (ANA-005).
 *
 * The command name matches the app/Config/Tasks.php schedule EXACTLY:
 *   $scheduler->command('retention:prune-analytics')->daily('04:00');
 * (Tasks.php already schedules it; this module never edits Tasks.php.)
 *
 * Idempotent (invariant 14): deletes only analytics_events rows strictly
 * older than AnalyticsRules::RETENTION_DAYS, in batches of 1000 —
 * re-running deletes nothing once the window is clean.
 *
 * @covers ANA-005
 */
final class PruneAnalyticsCommand extends BaseCommand
{
    /** @var string */
    protected $group = 'Retention';

    /** @var string MUST stay 'retention:prune-analytics' (Tasks.php match). */
    protected $name = 'retention:prune-analytics';

    /** @var string */
    protected $description = 'Prunes analytics_events rows past the retention window (batched, idempotent).';

    /** @var string */
    protected $usage = 'retention:prune-analytics';

    /**
     * @var array<string, string>
     */
    protected $arguments = [];

    /**
     * @var array<string, string>
     */
    protected $options = [];

    public function run(array $params): int
    {
        $deleted = Services::pruneAnalytics()->handle();

        CLI::write(
            sprintf(
                'Deleted %d analytics event rows older than %d days.',
                $deleted,
                AnalyticsRules::RETENTION_DAYS,
            ),
            'green',
        );

        return 0;
    }
}
