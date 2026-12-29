<?php

declare(strict_types=1);

namespace Modules\Analytics\Application\Recorder;

use Common\Log\CorrelationId;
use DateTimeImmutable;
use Modules\Analytics\Application\Contracts\AnalyticsRecorderInterface;
use Modules\Analytics\Domain\Contracts\AnalyticsEventRepositoryInterface;
use Modules\Analytics\Domain\Entities\AnalyticsEvent;
use Throwable;

/**
 * Best-effort analytics recorder (ANA-002; PRD §6.12).
 *
 * - PII scrubber: payload keys matching /email|password|token|secret|url/i
 *   are stripped (recursively) BEFORE persistence — rows stay pseudonymous
 *   (ids + counters only).
 * - Correlation: resolved from Common\Log\CorrelationId::current() at
 *   record time (the kernel DomainEvent base has no correlation field).
 * - Failure isolation: any Throwable is logged ('[analytics] record
 *   failed') and swallowed — analytics may never break a caller.
 * - Sampling: AnalyticsRules::SAMPLE_RATE ships at 1.0 (record all);
 *   enforcement is a TBD owner decision (PRD silent).
 *
 * @covers ANA-002
 */
final class AnalyticsRecorder implements AnalyticsRecorderInterface
{
    /** Payload keys matching this pattern are stripped before persistence. */
    private const SENSITIVE_KEY_PATTERN = '/email|password|token|secret|url/i';

    public function __construct(private readonly AnalyticsEventRepositoryInterface $repository)
    {
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function record(string $analyticsEventName, ?int $actorId, array $payload): void
    {
        $this->recordRow($analyticsEventName, null, $actorId, $this->now(), $payload);
    }

    /**
     * Richer internal entry used by the wildcard DomainEventRecorder:
     * domain provenance (source_module) and the event's own occurredAt
     * are preserved; the row's created_at stamps the insert.
     *
     * @param array<string, mixed> $payload
     * @param string|null          $eventId PM4-ANA-01: the replayed fact's outbox event id — the
     *                                    sink's idempotency key (a redelivery is a no-op)
     */
    public function recordRow(
        string $analyticsEventName,
        ?string $sourceModule,
        ?int $actorId,
        DateTimeImmutable $occurredAt,
        array $payload,
        ?string $eventId = null,
    ): void {
        try {
            $this->repository->insert(new AnalyticsEvent(
                null,
                $analyticsEventName,
                $sourceModule,
                $occurredAt,
                $actorId,
                CorrelationId::current(),
                $this->scrub($payload),
                $this->now(),
                $eventId,
            ));
        } catch (Throwable $failure) {
            log_message('error', '[analytics] record failed: {msg}', ['msg' => $failure->getMessage()]);
        }
    }

    /**
     * Strips sensitive keys recursively (value dropped, never stored).
     *
     * @param array<array-key, mixed> $payload
     *
     * @return array<array-key, mixed>
     */
    private function scrub(array $payload): array
    {
        $clean = [];

        foreach ($payload as $key => $value) {
            if (is_string($key) && preg_match(self::SENSITIVE_KEY_PATTERN, $key) === 1) {
                continue;
            }

            $clean[$key] = is_array($value) ? $this->scrub($value) : $value;
        }

        return $clean;
    }

    private function now(): DateTimeImmutable
    {
        return service('clock')->now();
    }
}
