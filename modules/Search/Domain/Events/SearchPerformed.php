<?php

declare(strict_types=1);

namespace Modules\Search\Domain\Events;

use Common\Events\DomainEvent;
use DateTimeImmutable;
use Modules\Search\Domain\ValueObjects\SearchFilters;
use Modules\Search\Domain\ValueObjects\SearchTerm;

/**
 * Search analytics fact: a search was performed (SRC-004, SHOULD).
 *
 * Event name is the PRD §6.12 minimum analytics event list name verbatim:
 * `catalog.search_performed` (emitted by the Search module; the `catalog.`
 * prefix follows the PRD's own analytics naming for storefront discovery
 * events).
 *
 * PII rule (PRD §6.12 / SRC-004 acceptance): the payload carries a
 * TRUNCATED SHA-256 hash of the normalized term — never the raw term,
 * unless the deployment explicitly enables opt-in sampling
 * (search.analyticsTermSamplingRate, default 0 = never). Retention is a
 * downstream concern owned by the future Analytics module (recorded in
 * the module report as NEEDS_REVIEW).
 *
 * Outbox seam note: emitted through Common\Contracts\OutboxInterface from a
 * READ-ONLY use case — there is no state-change transaction to append
 * inside (documented deviation from invariant 15's "same transaction"
 * wording; the outbox is the documented delivery channel from ARCHITECTURE
 * to the Analytics recorder). NullOutbox drops it until Notification lands.
 *
 * @covers SRC-004
 */
final class SearchPerformed extends DomainEvent
{
    public const NAME = 'catalog.search_performed';

    public function __construct(
        private readonly ?SearchTerm $term,
        private readonly int $resultCount,
        private readonly int $page,
        private readonly int $perPage,
        private readonly string $sort,
        private readonly SearchFilters $filters,
        private readonly ?int $actorId,
        private readonly string $correlationId,
        private readonly ?string $sampledTerm,
        ?DateTimeImmutable $occurredAt = null,
    ) {
        parent::__construct($occurredAt);
    }

    /**
     * Coarse, non-identifying aggregate key for the searched term —
     * truncated SHA-256 of the lowercased normalized term, mirroring
     * Identity's email-domain hash shape (PRD §6.12 hygiene).
     */
    public static function hashTerm(string $normalizedTerm): string
    {
        return substr(hash('sha256', mb_strtolower(trim($normalizedTerm), 'UTF-8')), 0, 16);
    }

    public function eventName(): string
    {
        return self::NAME;
    }

    /**
     * Search is a global analytics fact with no aggregate root; 0 is the
     * documented sentinel (the payload carries correlation/actor context).
     */
    public function aggregateId(): int|string
    {
        return 0;
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(): array
    {
        return [
            'term_hash'     => $this->term === null ? null : self::hashTerm($this->term->value()),
            'term_length'   => $this->term?->length(),
            'sampled_term'  => $this->sampledTerm,
            'has_term'      => $this->term !== null,
            'result_count'  => $this->resultCount,
            'zero_results'  => $this->resultCount === 0,
            'page'          => $this->page,
            'per_page'      => $this->perPage,
            'sort'          => $this->sort,
            'filters'       => $this->filters->toArray(),
            'actor_id'      => $this->actorId,
            'correlation_id' => $this->correlationId,
            'source_module' => 'search',
        ];
    }
}
