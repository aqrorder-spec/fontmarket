<?php

declare(strict_types=1);

namespace Modules\Notification\Infrastructure\Outbox;

use Common\Contracts\OutboxInterface;
use Common\Events\DomainEvent;
use Common\Identity\OpaqueId;
use Common\Time\Clock;
use CodeIgniter\Database\BaseConnection;

/**
 * THE transactional outbox implementation (ADR-0011; PRD §8.3 invariant 15;
 * this module owns outbox_events).
 *
 * append() inserts a pending row through the SHARED database connection
 * (CI4's db() is a singleton) so the insert joins the caller's open
 * transaction: if the business write rolls back, the outbox row rolls back
 * with it; if it commits, the row is durable and `spark outbox:process`
 * publishes it post-commit. There is deliberately NO try/catch here —
 * swallowing an insert failure would break exactly-once publication.
 *
 * KERNEL WIRING NOTE: `service('outbox')` still resolves NullOutbox until
 * app/Config/Services::outbox() is rewired by the kernel owner to
 * Modules\Notification\Config\Services::databaseOutbox() (the module's own
 * Config\Services registers the factory; it must NOT edit the kernel file).
 */
final class DatabaseOutbox implements OutboxInterface
{
    /** Outbox event id prefix (event_id column: 'OE-' + 22-char OpaqueId). */
    public const EVENT_ID_PREFIX = 'OE-';

    public function __construct(
        private readonly BaseConnection $db,
        private readonly Clock $clock,
    ) {
    }

    /**
     * Append a domain event to the outbox in the CURRENT transaction.
     */
    public function append(DomainEvent $event): void
    {
        $now = $this->clock->now()->format('Y-m-d H:i:s');

        // Insert failures propagate on purpose: they roll back WITH the
        // caller's transaction (invariant 15).
        $this->db->table('outbox_events')->insert([
            'event_id'        => self::newEventId(),
            'event_name'      => $event->eventName(),
            'aggregate_id'    => (string) $event->aggregateId(),
            'occurred_at'     => $event->occurredAt()->format('Y-m-d H:i:s'),
            'source_module'   => self::sourceModuleOf($event->eventName()),
            'schema_version'  => max(1, (int) $event->schemaVersion),
            'payload'         => self::encodePayload($event->payload()),
            'status'          => 'pending',
            'attempts'        => 0,
            'next_attempt_at' => null,
            'last_error'      => null,
            'created_at'      => $now,
            'updated_at'      => $now,
        ]);
    }

    /**
     * Source module of an event name: the prefix before the first dot
     * ('catalog.product_published' → 'catalog'). NULL for dotless names.
     */
    public static function sourceModuleOf(string $eventName): ?string
    {
        $dot = strpos($eventName, '.');

        if ($dot === false || $dot === 0) {
            return null;
        }

        $module = substr($eventName, 0, $dot);

        // Column budget VARCHAR(50); dot prefix can never be empty here.
        return substr($module, 0, 50) ?: null;
    }

    /** 'OE-' + OpaqueId (22 chars) → 25 chars, fits the VARCHAR(40) column. */
    private static function newEventId(): string
    {
        return self::EVENT_ID_PREFIX . (string) OpaqueId::generate();
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function encodePayload(array $payload): string
    {
        // JSON_THROW_ON_ERROR: a non-serializable payload is a contract
        // violation that must fail the append (and the caller's transaction).
        return (string) json_encode(
            $payload,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );
    }
}
