<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Search;

use DateTimeImmutable;
use Modules\Search\Domain\Events\SearchPerformed;
use Modules\Search\Domain\ValueObjects\SearchCriteria;
use Modules\Search\Domain\ValueObjects\SearchFilters;
use Modules\Search\Domain\ValueObjects\SearchTerm;
use Tests\Support\TestCase;

/**
 * SearchPerformed analytics event contract (SRC-004): PRD §6.12 verbatim
 * event name `catalog.search_performed`, PII-safe payload (truncated term
 * hash — never the raw term unless opt-in sampling supplies one), stable
 * hash shape, envelope fields (correlation id, source module, actor id),
 * and schema version carried by the Common\Events\DomainEvent base.
 *
 * @covers SRC-004
 */
final class SearchPerformedEventTest extends TestCase
{
    public function testEventContractShape(): void
    {
        $at    = new DateTimeImmutable('2026-12-18 00:00:00 UTC');
        $event = new SearchPerformed(
            SearchTerm::fromUserInput('Grotesk'),
            42,
            2,
            24,
            'relevance',
            SearchFilters::fromUserInput(['classification' => 'serif']),
            7,
            'req_abc123',
            null,
            $at,
        );

        $this->assertSame('catalog.search_performed', $event->eventName());
        $this->assertSame(0, $event->aggregateId(), 'Global analytics fact: 0 sentinel aggregate.');
        $this->assertSame($at, $event->occurredAt());
        $this->assertSame(1, $event->schemaVersion);

        $payload = $event->payload();

        $this->assertSame(SearchPerformed::hashTerm('Grotesk'), $payload['term_hash']);
        $this->assertSame(7, $payload['term_length']);
        $this->assertNull($payload['sampled_term']);
        $this->assertTrue($payload['has_term']);
        $this->assertSame(42, $payload['result_count']);
        $this->assertFalse($payload['zero_results']);
        $this->assertSame(2, $payload['page']);
        $this->assertSame(24, $payload['per_page']);
        $this->assertSame('relevance', $payload['sort']);
        $this->assertSame(['classification' => 'serif'], $payload['filters']);
        $this->assertSame(7, $payload['actor_id']);
        $this->assertSame('req_abc123', $payload['correlation_id']);
        $this->assertSame('search', $payload['source_module']);
    }

    public function testPayloadCarriesNoRawTermByDefault(): void
    {
        $event = new SearchPerformed(
            SearchTerm::fromUserInput('persona-sensitive-query@example.test'),
            0,
            1,
            24,
            'newest',
            SearchFilters::fromUserInput([]),
            null,
            'req_test',
            null,
        );

        $serialized = json_encode($event->payload(), JSON_THROW_ON_ERROR);

        $this->assertStringNotContainsString('persona-sensitive-query@example.test', $serialized);
        $this->assertStringNotContainsString('persona-sensitive-query', $serialized);
        $this->assertTrue($event->payload()['zero_results']);
    }

    public function testTermlessSearchesStillEmitAggregateFacts(): void
    {
        $event = new SearchPerformed(
            null,
            5,
            1,
            24,
            'newest',
            SearchFilters::fromUserInput(['price_max' => '2000']),
            null,
            'req_test',
            null,
        );

        $payload = $event->payload();

        $this->assertNull($payload['term_hash']);
        $this->assertNull($payload['term_length']);
        $this->assertFalse($payload['has_term']);
        $this->assertSame(['price_max' => 2000], $payload['filters']);
    }

    public function testTermHashIsDeterministicTruncatedAndNonReversible(): void
    {
        $hash = SearchPerformed::hashTerm('Grotesk');

        $this->assertSame($hash, SearchPerformed::hashTerm('grotesk'));
        $this->assertSame($hash, SearchPerformed::hashTerm('  GROTESK  '));
        $this->assertSame(16, strlen($hash));
        $this->assertMatchesRegularExpression('/^[a-f0-9]{16}$/', $hash);
        $this->assertStringNotContainsString('grotesk', $hash);
    }

    public function testSampledTermOnlyAppearsWhenExplicitlyProvided(): void
    {
        // The application query supplies sampledTerm ONLY behind the
        // opt-in env rate (default 0 = never); the event itself just
        // carries what it was given — this pins that contract.
        $event = new SearchPerformed(
            SearchTerm::fromUserInput('grotesk'),
            1,
            1,
            24,
            'relevance',
            SearchFilters::fromUserInput([]),
            null,
            'req_test',
            'grotesk',
        );

        $this->assertSame('grotesk', $event->payload()['sampled_term']);
    }
}
