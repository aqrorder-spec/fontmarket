<?php

declare(strict_types=1);

namespace Modules\Notification\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Modules\Notification\Config\NotificationRules;
use Modules\Notification\Config\Services as NotificationServices;

/**
 * Outbox drain entrypoint: `spark outbox:process [limit]` (PRD §6.13 NOT;
 * ADR-0011).
 *
 * The command name matches Config\Tasks EXACTLY ('outbox:process', scheduled
 * everyMinute) — the worker register runs `php spark tasks` via cron
 * (ADR-0004). Idempotent by design: rows are claimed with a lease, replays
 * hit idempotent subscribers, and crashed drains self-heal through lease
 * expiry (invariant 14).
 *
 * NEEDS_REVIEW (ADR-0014): PRD §6.13 prescribes queue-backed dispatch; the
 * queue package has no vendor tree in this authoring sandbox (WAV-01), so
 * the synchronous drain below is the authored MVP posture. Swapping the
 * processor's body for a queue-backed worker is the post-install step; the
 * queue API is intentionally NOT guessed here.
 *
 * CI4 BaseCommand surface ($group/$name/$description/$usage + run(array
 * $params)) is the stable 4.x public API; output goes through the equally
 * stable CodeIgniter\CLI\CLI facade (NEEDS_REVIEW only insofar as the
 * authoring sandbox has no vendor tree to compile-check against — WAV-01).
 */
final class OutboxProcessCommand extends BaseCommand
{
    /** @var string */
    protected $group = 'notification';

    /** @var string MUST match the scheduled command in Config\Tasks exactly. */
    protected $name = 'outbox:process';

    /** @var string */
    protected $description = 'Drain the transactional outbox: replay due events to subscribers (email delivery, projections).';

    /** @var list<string> */
    protected $usage = [
        'spark outbox:process [limit]',
    ];

    /** @var list<array{string, string}> */
    protected $arguments = [
        'limit' => 'Maximum rows to process this pass (default ' . NotificationRules::OUTBOX_BATCH . ').',
    ];

    /**
     * PM-RIDER-01 (PM-AUD-05 §1.6d): the bounded limit resolution — a
     * manual value is clamped to OUTBOX_BATCH_MAX; a zero/negative/absent
     * value resolves the scheduled default (OUTBOX_BATCH). Public static
     * so the bound is unit-pinable without booting the drain itself.
     */
    public static function boundedLimit(int $input): int
    {
        return $input > 0
            ? min($input, NotificationRules::OUTBOX_BATCH_MAX)
            : NotificationRules::OUTBOX_BATCH;
    }

    /**
     * @param array<string, mixed>|list<string> $params
     */
    public function run(array $params): void
    {
        // PM-RIDER-01 (PM-AUD-05 §1.6d): the manual limit is bounded to
        // OUTBOX_BATCH_MAX — the (int) cast previously accepted any value
        // (999999999) with no bound; the default resolution stays.
        $published = NotificationServices::outboxProcessor()->process(
            self::boundedLimit((int) ($params[0] ?? 0)),
        );

        if ($published > 0) {
            CLI::write(sprintf('Outbox drain: published %d event(s).', $published), 'green');

            return;
        }

        CLI::write('Outbox drain: nothing to publish (no due rows).', 'yellow');
    }
}
