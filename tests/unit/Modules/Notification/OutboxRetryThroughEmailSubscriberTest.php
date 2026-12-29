<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Notification;

use Common\Events\EventDispatcher;
use Common\Contracts\EmailSenderInterface;
use Common\Time\Clock;
use DateTimeImmutable;
use Modules\Notification\Application\Commands\DispatchEmailNotification;
use Modules\Notification\Application\OutboxProcessor;
use Modules\Notification\Domain\Entities\OutboxEvent;
use Modules\Notification\Domain\Enums\AttemptStatus;
use Modules\Notification\Domain\Enums\OutboxStatus;
use RuntimeException;
use Tests\Support\Notification\FakeUserQuery;
use Tests\Support\Notification\FixedClock;
use Tests\Support\Notification\InMemoryAttemptRepository;
use Tests\Support\Notification\InMemoryOutboxEventRepository;
use Tests\Support\Notification\InMemoryTemplateRepository;
use Tests\Support\Notification\SpyEmail;
use Tests\Support\Notification\StubOrderRecipientQuery;
use Tests\Support\TestCase;

/**
 * PM5-REM-02 (PM-AUD-05 PM5-NOT-02): the end-to-end redelivery discipline
 * over the REAL drain machinery — the email subscriber is an idempotent
 * consumer whose transport failure reaches the processor's budget (typed
 * rethrow → bounded backoff retry), and whose co-subscribers' effects stay
 * single across the retry (the Finance adjustment shape the audit named).
 *
 * @covers \Modules\Notification\Application\Commands\DispatchEmailNotification
 * @covers \Modules\Notification\Application\OutboxProcessor::process
 */
final class OutboxRetryThroughEmailSubscriberTest extends TestCase
{
    public function testATransportFailureRetriesWithBackoffThenSendsOnce(): void
    {
        $attempts = new InMemoryAttemptRepository();
        $email    = new RetryingEmail([new RuntimeException('SMTP connection refused')]);

        $handler = new DispatchEmailNotification(
            new InMemoryTemplateRepository(),
            $attempts,
            FakeUserQuery::withEmails([42 => 'buyer42@example.test']),
            $email,
            new FixedClock(),
            new StubOrderRecipientQuery(),
        );

        $dispatcher = new EventDispatcher();
        $dispatcher->subscribe('finance.refund_processed', $handler->handle(...));

        $events = new InMemoryOutboxEventRepository();
        $rowId  = $events->insert(new OutboxEvent(
            id: null,
            eventId: 'OE-pm5n02-1',
            eventName: 'finance.refund_processed',
            aggregateId: '42',
            occurredAt: '2026-12-29 12:00:00',
            sourceModule: 'finance',
            schemaVersion: 1,
            payload: ['buyer_id' => 42],
            status: OutboxStatus::Pending,
            attempts: 0,
        ));

        $clock     = new AdvancingClock('2026-12-29 12:00:00');
        $processor = new OutboxProcessor($events, $dispatcher, $clock);

        // (1) First drain: the transport throws — the row must NOT be
        // processed; the failure is recorded as an attempt and the row is
        // rescheduled with the bounded backoff.
        $published = $processor->process(10);

        self::assertSame(0, $published, 'a failed transport publishes nothing this pass.');

        $row = $events->findById($rowId);

        self::assertNotNull($row);
        self::assertSame(OutboxStatus::Pending, $row->status);
        self::assertSame(1, $row->attempts);
        self::assertSame('2026-12-29 12:00:02', $row->nextAttemptAt, 'backoff = base 2^1 seconds.');
        self::assertSame('SMTP connection refused', $row->lastError);

        // (2) Before the backoff elapses the row is not due.
        $clock->advance('+1 second');
        self::assertSame(0, $processor->process(10), 'the row is not due before the backoff elapses.');

        // (3) After the backoff the row is due; the transport has
        // recovered; the email is sent EXACTLY ONCE in total.
        $clock->advance('+1 second');

        $published = $processor->process(10);

        self::assertSame(1, $published);

        $row = $events->findById($rowId);

        self::assertNotNull($row);
        self::assertSame(OutboxStatus::Processed, $row->status, 'the row drains after the retry.');

        $statuses = array_map(
            static fn ($attempt): string => $attempt->status->value,
            $attempts->listForOutboxEvent($rowId),
        );

        self::assertSame(['failed', 'sent'], $statuses, 'one failed attempt + one sent attempt — exactly one send across the whole retry.');

        self::assertCount(1, $email->sent, 'the email landed exactly once in total.');
    }

    public function testAFinanceRefundAdjustmentIsBookedOnceAcrossAnEmailRetry(): void
    {
        // The audit's named shape: `finance.refund_processed` carries BOTH
        // Finance's settlement-subscriber (the booked adjustment — the
        // idempotent arm modeled here by a keyed counter) and the email
        // subscriber. The email transport fails once; the outbox retries
        // the row; the ADJUSTMENT must stay single across the retry.
        $attempts  = new InMemoryAttemptRepository();
        $email     = new RetryingEmail([new RuntimeException('SMTP down for the refund email')]);
        $booked    = [];

        $handler = new DispatchEmailNotification(
            new InMemoryTemplateRepository(),
            $attempts,
            FakeUserQuery::withEmails([42 => 'buyer42@example.test']),
            $email,
            new FixedClock(),
            new StubOrderRecipientQuery(),
        );

        $dispatcher = new EventDispatcher();
        // Finance's idempotent arm stands in FIRST (the co-subscriber):
        // booked once per (refund_ref, kind) — the real RecordRefundAdjustment
        // discipline; a second delivery of the same fact books nothing.
        $dispatcher->subscribe('finance.refund_processed', static function ($event) use (&$booked): void {
            $payload = $event->payload();
            $key     = $payload['refund_ref'] . ':adjustment';

            if (isset($booked[$key])) {
                return;
            }

            $booked[$key] = true;
        });
        $dispatcher->subscribe('finance.refund_processed', $handler->handle(...));

        $events = new InMemoryOutboxEventRepository();
        $rowId  = $events->insert(new OutboxEvent(
            id: null,
            eventId: 'OE-pm5n02-2',
            eventName: 'finance.refund_processed',
            aggregateId: '42',
            occurredAt: '2026-12-29 12:00:00',
            sourceModule: 'finance',
            schemaVersion: 1,
            payload: ['buyer_id' => 42, 'refund_ref' => 'REF-PM5-02'],
            status: OutboxStatus::Pending,
            attempts: 0,
        ));

        $clock     = new AdvancingClock('2026-12-29 12:00:00');
        $processor = new OutboxProcessor($events, $dispatcher, $clock);

        // (1) The transport failure: the row is retried (attempts 1).
        $processor->process(10);

        self::assertSame(['REF-PM5-02:adjustment' => true], $booked, 'the adjustment booked once on the FIRST delivery.');

        // (2) The retry round: the row is due again after the backoff; the
        // transport has recovered.
        $clock->advance('+2 seconds');

        $processor->process(10);

        // The retry demonstrably happened: two email attempts (failed +
        // sent) on the same outbox row.
        $statuses = array_map(
            static fn ($attempt): string => $attempt->status->value,
            $attempts->listForOutboxEvent($rowId),
        );
        self::assertSame(['failed', 'sent'], $statuses, 'the outbox row was delivered twice (the retry happened).');

        self::assertSame(
            ['REF-PM5-02:adjustment' => true],
            $booked,
            'PM5-NOT-02: the email retry re-dispatches the event, and the idempotent co-subscriber\'s effect stays single — never one adjustment per retry.',
        );
    }
}

/**
 * Transport double: throws the queued failures in order, then accepts and
 * records every later message (the once-recovered SMTP shape).
 */
final class RetryingEmail implements EmailSenderInterface
{
    /** @var list<array{to: string, subject: string, body: string}> */
    public array $sent = [];

    /** @var list<Throwable> */
    private array $failures;

    /** @param list<Throwable> $failures */
    public function __construct(array $failures)
    {
        $this->failures = $failures;
    }

    public function send(string $to, string $subject, string $htmlBody): bool
    {
        if ($this->failures !== []) {
            throw array_shift($this->failures);
        }

        $this->sent[] = ['to' => $to, 'subject' => $subject, 'body' => $htmlBody];

        return true;
    }
}

/**
 * Deterministic clock with a manual advance() so backoff windows can
 * elapse inside a single test (mirrors the Finance retry lane's double).
 */
final class AdvancingClock implements Clock
{
    private DateTimeImmutable $now;

    public function __construct(string $now)
    {
        $this->now = new DateTimeImmutable($now, new \DateTimeZone('UTC'));
    }

    public function now(): DateTimeImmutable
    {
        return $this->now;
    }

    public function nowString(): string
    {
        return $this->now->format('Y-m-d H:i:s');
    }

    public function advance(string $modifier): void
    {
        $this->now = $this->now->modify($modifier);
    }
}
