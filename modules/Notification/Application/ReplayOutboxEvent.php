<?php

declare(strict_types=1);

namespace Modules\Notification\Application;

use Common\Authorization\ActorContext;
use Common\Authorization\AuthorizationDeniedException;
use Common\Authorization\Authorizer;
use Common\Authorization\Permissions;
use Common\Contracts\AuditWriterInterface;
use Modules\Notification\Domain\Contracts\OutboxEventRepositoryInterface;
use Modules\Notification\Domain\Entities\OutboxEvent;
use Modules\Notification\Domain\Exceptions\OutboxRowNotFound;

/**
 * Operator replay of ONE outbox row (PM-RIDER-03, PM-AUD-05 PM5-NOT-04
 * tooling half): `spark outbox:replay <event_id> --by=<operatorUserId>`.
 *
 * The separately-authorized surface (the payment resolve-refund CLI
 * recipe): the operator's identity is resolved from the REAL RBAC
 * directory (ActorContextFactory::forUserId, never a self-asserted grant)
 * and gated on NOTIFICATION_TEMPLATES_MANAGE — the module's operator
 * permission, the TemplateCrud precedent. The replay itself runs through
 * OutboxProcessor::replayOne — the SAME claim/dispatch/fenced-terminal
 * machinery as the drain, never a bare re-dispatch — and the operator's
 * action lands an audit row (action, event id, event name, verdict).
 *
 * The retention half of PM5-NOT-04 stays owner-side (the owner-note
 * family), recorded OPEN — nothing here decides it.
 *
 * @covers PM5-NOT-04
 */
final class ReplayOutboxEvent
{
    public function __construct(
        private readonly OutboxEventRepositoryInterface $events,
        private readonly OutboxProcessor $processor,
        private readonly AuditWriterInterface $audit,
    ) {
    }

    /**
     * @throws AuthorizationDeniedException missing notification.templates.manage
     * @throws OutboxRowNotFound            unknown event_id
     *
     * @return OutboxEvent the row AFTER the replay attempt (status + attempts)
     */
    public function handle(ActorContext $actor, string $eventId): OutboxEvent
    {
        Authorizer::forActor($actor)->requirePermission(Permissions::NOTIFICATION_TEMPLATES_MANAGE);

        $event = $this->events->findByEventId($eventId);

        if ($event === null) {
            throw OutboxRowNotFound::forEventId($eventId);
        }

        $id = (int) $event->id;

        $performed = $this->processor->replayOne($id);

        $after = $this->events->findById($id) ?? $event;

        $this->audit->record(
            'outbox.replayed',
            'outbox_event',
            $id,
            [
                'event_id'     => $eventId,
                'event_name'   => $event->eventName,
                'operator_id'  => $actor->userId,
                'performed'    => $performed,
                'result_status' => $after->status->value,
                'attempts'     => $after->attempts,
                'correlation_id' => $actor->correlationId,
            ],
        );

        return $after;
    }
}
