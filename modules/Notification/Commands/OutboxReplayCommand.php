<?php

declare(strict_types=1);

namespace Modules\Notification\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Common\Authorization\ActorContextFactory;
use Modules\Notification\Application\ReplayOutboxEvent;
use Modules\Notification\Config\Services as NotificationServices;

/**
 * Operator replay of ONE outbox row: `spark outbox:replay <event_id>
 * --by=<operatorUserId>` (PM-RIDER-03, PM-AUD-05 PM5-NOT-04 tooling half
 * — the dead-letter/re-notify surface the audit asked for).
 *
 * The operator identity is resolved from the REAL RBAC directory
 * (ActorContextFactory::forUserId — a self-asserted id that names no
 * principal, or a principal without notification.templates.manage,
 * fails closed at the use case's gate). The replay rides the drain's
 * own claim/dispatch/fenced-terminal machinery; the subscribers' dedupe
 * gates make the redelivery safe. The action lands an audit row
 * (outbox.replayed) with the operator's identity and the verdict.
 *
 * @covers PM5-NOT-04
 */
final class OutboxReplayCommand extends BaseCommand
{
    /** @var string */
    protected $group = 'notification';

    /** @var string */
    protected $name = 'outbox:replay';

    /** @var string */
    protected $description = 'Replay one outbox event by its event_id through the drain machinery (operator action; audited).';

    /** @var list<string> */
    protected $usage = [
        'spark outbox:replay <event_id> --by=<operatorUserId>',
    ];

    /** @var list<array{string, string}> */
    protected $arguments = [
        'event_id' => 'The row\'s public event_id (the "OE-…" string).',
    ];

    /**
     * @param array<string, mixed>|list<string> $params
     */
    public function run(array $params): int
    {
        $eventId = isset($params[0]) ? trim((string) $params[0]) : '';

        if ($eventId === '') {
            CLI::error('An event_id positional argument is required.');

            return 1;
        }

        $operatorId = (int) (CLI::getOption('by') ?? 0);

        if ($operatorId <= 0) {
            CLI::error('The replay requires --by=<operatorUserId> (the operator identity is the audit record).');

            return 1;
        }

        $actor = ActorContextFactory::forUserId($operatorId);

        if ($actor === null) {
            CLI::error(sprintf('User id %d resolves to no principal — the replay fails closed.', $operatorId));

            return 1;
        }

        try {
            $after = NotificationServices::replayOutboxEvent()->handle($actor, $eventId);
        } catch (\Common\Authorization\AuthorizationDeniedException $refused) {
            CLI::write(sprintf('outbox:replay %s — REFUSED: %s', $eventId, $refused->getMessage()), 'red');

            return 1;
        } catch (\Modules\Notification\Domain\Exceptions\OutboxRowNotFound $refused) {
            CLI::write(sprintf('outbox:replay %s — REFUSED: %s', $eventId, $refused->getMessage()), 'red');

            return 1;
        }

        CLI::write(sprintf(
            'outbox:replay %s — replayed: event "%s" now %s after %d attempt(s) (operator %d; audited).',
            $eventId,
            $after->eventName,
            $after->status->value,
            $after->attempts,
            $operatorId,
        ), 'green');

        return 0;
    }
}
