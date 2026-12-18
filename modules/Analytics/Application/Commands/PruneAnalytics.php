<?php

declare(strict_types=1);

namespace Modules\Analytics\Application\Commands;

use DateTimeImmutable;
use InvalidArgumentException;
use Modules\Analytics\Config\AnalyticsRules;
use Modules\Analytics\Domain\Contracts\AnalyticsEventRepositoryInterface;

/**
 * Retention prune for analytics_events (ANA-005; scheduled daily 04:00 as
 * spark 'retention:prune-analytics' — app/Config/Tasks.php already
 * schedules that exact name; this module never edits Tasks.php).
 *
 * Deletes rows strictly older than AnalyticsRules::RETENTION_DAYS in
 * batches of BATCH_SIZE. Idempotent and safe to re-run (invariant 14):
 * a second run deletes nothing.
 *
 * @covers ANA-005
 */
final class PruneAnalytics
{
    public const BATCH_SIZE = 1000;

    public function __construct(
        private readonly AnalyticsEventRepositoryInterface $repository,
        private readonly ?DateTimeImmutable $now = null,
        private readonly int $batchSize = self::BATCH_SIZE,
    ) {
        if ($this->batchSize < 1) {
            throw new InvalidArgumentException('Batch size must be >= 1.');
        }
    }

    /**
     * Rows deleted (0 when nothing is past the retention window).
     */
    public function handle(): int
    {
        $now    = $this->now ?? service('clock')->now();
        $cutoff = $now->modify(sprintf('-%d days', AnalyticsRules::RETENTION_DAYS));

        $deleted = 0;

        // Batched deletes keep each statement bounded; the loop ends as
        // soon as a batch comes back short (nothing older remains).
        while (true) {
            $batch = $this->repository->deleteOlderThan($cutoff, $this->batchSize);

            $deleted += $batch;

            if ($batch < $this->batchSize) {
                break;
            }
        }

        return $deleted;
    }
}
