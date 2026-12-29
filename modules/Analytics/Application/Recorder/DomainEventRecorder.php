<?php

declare(strict_types=1);

namespace Modules\Analytics\Application\Recorder;

use Common\Events\DomainEvent;
use Modules\Analytics\Config\AnalyticsRules;
use Throwable;

/**
 * Wildcard subscriber target (ANA-001; PRD §6.12): converts every domain
 * event published through Common\Events\EventDispatcher into one
 * analytics_events row via AnalyticsRecorder.
 *
 * Wired in Config\Services::register() with:
 *
 *   service('eventDispatcher')->subscribeToAll(
 *       static function (DomainEvent $event): void {
 *           self::domainEventRecorder()->recordDomainEvent($event);
 *       },
 *   );
 *
 * NOTE: the closure body MUST be a statement block — an arrow function
 * `fn (): void => expr` implicitly returns the expression and fatals with
 * "A void method must not return a value" (PHP raises it when the closure
 * is created during boot).
 *
 * Kernel event-base contract (Common\Events\DomainEvent) is
 * eventName() / aggregateId() / payload() / occurredAt() with NO actor or
 * correlation fields, so:
 *   - the actor is extracted from the payload (buyer_id|user_id|
 *     creator_id|actor_id, first hit; NULL when absent), and
 *   - correlation is resolved at record time from
 *     Common\Log\CorrelationId::current() (inside AnalyticsRecorder).
 * Aggregate id + original occurredAt + schema version are preserved as
 * PII-free payload meta keys because the row stamps its own occurred_at.
 *
 * NEVER breaks the dispatcher: the whole body is wrapped in try/Throwable
 * (belt-and-braces with AnalyticsRecorder's own swallow).
 *
 * @covers ANA-001
 */
final class DomainEventRecorder
{
    /** Payload keys probed for the acting user id (first hit wins). */
    private const ACTOR_KEYS = ['buyer_id', 'user_id', 'creator_id', 'actor_id'];

    public function __construct(private readonly AnalyticsRecorder $recorder)
    {
    }

    public function recordDomainEvent(DomainEvent $event): void
    {
        try {
            $domainName = $event->eventName();
            $payload    = $event->payload();

            $this->recorder->recordRow(
                AnalyticsRules::analyticsNameFor($domainName),
                AnalyticsRules::sourceModuleFor($domainName),
                $this->actorIdFrom($payload),
                $event->occurredAt(),
                $this->withEventMeta($event, $payload),
                // PM4-ANA-01: a REPLAY carries the outbox row's event id — one
                // id, one fact (the outbox delivers at least once).
                $event->eventId(),
            );
        } catch (Throwable $failure) {
            log_message('error', '[analytics] domain-event record failed: {msg}', ['msg' => $failure->getMessage()]);
        }
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    private function actorIdFrom(array $payload): ?int
    {
        foreach (self::ACTOR_KEYS as $key) {
            if (isset($payload[$key]) && is_numeric($payload[$key])) {
                return (int) $payload[$key];
            }
        }

        return null;
    }

    /**
     * Kernel meta: aggregate id, original occurredAt and schema version
     * travel as payload keys (payload keys from the event win).
     *
     * @param array<array-key, mixed> $payload
     *
     * @return array<array-key, mixed>
     */
    private function withEventMeta(DomainEvent $event, array $payload): array
    {
        return $payload + [
            '_aggregate_id'   => $event->aggregateId(),
            '_occurred_at'    => $event->occurredAt()->format(DATE_ATOM),
            '_schema_version' => $event->schemaVersion,
        ];
    }
}
