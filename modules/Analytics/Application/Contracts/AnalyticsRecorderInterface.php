<?php

declare(strict_types=1);

namespace Modules\Analytics\Application\Contracts;

/**
 * Cross-module analytics recording seam (PRD §6.12; ANA-002).
 *
 * Read-path / edge events that carry no domain fact (and thus no domain
 * event) are recorded directly through this interface by the emitting
 * module — the documented §6.12 direct-record seam list (all wired;
 * emission proven by MinimumEventCoverageTest):
 *   catalog.product_viewed, catalog.specimen_interacted, cart.item_added,
 *   delivery.download_failed
 *
 * Implementations MUST be best-effort: never throw into the caller —
 * failures are logged as '[analytics] record failed' and swallowed.
 * Payload keys matching /email|password|token|secret|url/i are stripped
 * before persistence (PII discipline; rows stay pseudonymous: ids,
 * counters, slugs only). Correlation is captured from
 * Common\Log\CorrelationId::current() at record time — the kernel
 * DomainEvent base has no correlation field.
 */
interface AnalyticsRecorderInterface
{
    /**
     * @param string               $analyticsEventName PRD §6.12 analytics name
     * @param int|null             $actorId            acting user id, or NULL
     * @param array<string, mixed> $payload            PII-free context
     */
    public function record(string $analyticsEventName, ?int $actorId, array $payload): void;
}
