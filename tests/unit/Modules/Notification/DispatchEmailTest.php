<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Notification;

use Common\Events\DomainEvent;
use DateTimeImmutable;
use Modules\Notification\Application\Commands\DispatchEmailNotification;
use Modules\Notification\Application\ReplayedDomainEvent;
use Modules\Notification\Domain\Entities\NotificationAttempt;
use Modules\Notification\Domain\Entities\NotificationTemplate;
use Modules\Notification\Domain\Enums\AttemptStatus;
use Modules\Notification\Domain\Exceptions\EmailTransportFailed;
use RuntimeException;
use Tests\Support\Notification\FakeUserQuery;
use Tests\Support\Notification\FixedClock;
use Tests\Support\Notification\InMemoryAttemptRepository;
use Tests\Support\Notification\InMemoryTemplateRepository;
use Tests\Support\Notification\SpyEmail;
use Tests\Support\Notification\StubOrderRecipientQuery;
use Tests\Support\TestCase;

/**
 * DispatchEmailNotification behavior with every seam faked: recipient
 * resolution per payload key, neutral fallback when no template row exists,
 * token rendering when one does, attempt recording for every outcome, and —
 * above all — dispatch resilience (email failures never throw).
 *
 * @covers \Modules\Notification\Application\Commands\DispatchEmailNotification::handle
 */
final class DispatchEmailTest extends TestCase
{
    private InMemoryAttemptRepository $attempts;

    protected function setUp(): void
    {
        parent::setUp();

        $this->attempts = new InMemoryAttemptRepository();
    }

    /**
     * @dataProvider provideRecipientKeys
     */
    public function testRecipientIsResolvedFromEachSupportedPayloadKey(string $key): void
    {
        $email = new SpyEmail();

        $handler = $this->handler($email, FakeUserQuery::withEmails([42 => 'buyer42@example.test']));

        $handler->handle($this->replayed('payment.succeeded', [$key => 42]));

        $this->assertCount(1, $email->sent);
        $this->assertSame('buyer42@example.test', $email->sent[0]['to']);

        $attempt = $this->lastAttempt();

        $this->assertNotNull($attempt);
        $this->assertSame(AttemptStatus::Sent, $attempt->status);
        $this->assertSame('buyer42@example.test', $attempt->recipient);
        $this->assertSame('email.payment_confirmation', $attempt->templateKey);
    }

    /**
     * @return list<array{string}>
     */
    public static function provideRecipientKeys(): array
    {
        return [
            ['buyer_id'],
            ['user_id'],
            ['creator_id'],
            ['actor_id'],
        ];
    }

    public function testEventsWithoutRecipientKeyAreSkippedWithoutEmail(): void
    {
        $email = new SpyEmail();

        $this->handler($email)->handle($this->replayed('order.created', ['order_id' => 9]));

        $this->assertCount(0, $email->sent);

        $attempt = $this->lastAttempt();

        $this->assertNotNull($attempt);
        $this->assertSame(AttemptStatus::Skipped, $attempt->status);
        $this->assertStringContainsString('recipient id key', (string) $attempt->error);
    }

    public function testUnknownRecipientUsersAreSkipped(): void
    {
        $email = new SpyEmail();

        $this->handler($email, FakeUserQuery::withEmails([42 => 'known@example.test']))
            ->handle($this->replayed('order.created', ['buyer_id' => 999]));

        $this->assertCount(0, $email->sent);

        $attempt = $this->lastAttempt();

        $this->assertNotNull($attempt);
        $this->assertSame(AttemptStatus::Skipped, $attempt->status);
        $this->assertStringContainsString('#999', (string) $attempt->error);
    }

    public function testNeutralFallbackRendersWhenNoTemplateRowExists(): void
    {
        $email   = new SpyEmail();
        $handler = $this->handler($email);

        $handler->handle($this->replayed('order.created', ['order_id' => 1001, 'buyer_id' => 42]));

        $this->assertCount(1, $email->sent);
        $this->assertSame('Notification: order.created', $email->sent[0]['subject']);
        // Neutral body: factual event name + aggregate reference, no invented copy.
        $this->assertStringContainsString('order.created', $email->sent[0]['body']);
        $this->assertStringContainsString('1001', $email->sent[0]['body']);
        $this->assertStringContainsString('email.order_receipt', $email->sent[0]['body']);

        $this->assertSame(AttemptStatus::Sent, $this->lastAttempt()?->status);
    }

    public function testConfiguredTemplateRendersWithPayloadTokens(): void
    {
        $templates = new InMemoryTemplateRepository();
        $templates->insert(new NotificationTemplate(
            id: null,
            templateKey: 'email.order_receipt',
            name: 'Order receipt',
            subject: 'Your order {order_id} is confirmed',
            bodyHtml: '<p>Order {order_id} for buyer {buyer_id}: thanks.</p>',
            version: 1,
            isActive: true,
        ));

        $email = new SpyEmail();

        $this->handler($email, templates: $templates)
            ->handle($this->replayed('order.created', ['order_id' => 1001, 'buyer_id' => 42]));

        $this->assertCount(1, $email->sent);
        $this->assertSame('Your order 1001 is confirmed', $email->sent[0]['subject']);
        $this->assertSame('<p>Order 1001 for buyer 42: thanks.</p>', $email->sent[0]['body']);
    }

    public function testTransportRejectionRecordsFailedAttemptWithoutThrowing(): void
    {
        $email = new SpyEmail(accepts: false);

        $handler = $this->handler($email);

        // A soft rejection (send() answers false) is a recorded failed
        // attempt — no exception was thrown, none is rethrown.
        $handler->handle($this->replayed('finance.refund_processed', ['buyer_id' => 42]));

        $attempt = $this->lastAttempt();

        $this->assertNotNull($attempt);
        $this->assertSame(AttemptStatus::Failed, $attempt->status);
        $this->assertStringContainsString('rejected', (string) $attempt->error);
    }

    public function testTransportExceptionRecordsFailedAttemptWithoutThrowing(): void
    {
        $email       = new SpyEmail();
        $email->exception = new RuntimeException('SMTP connection refused');

        $handler = $this->handler($email);

        // PM5-REM-02 (PM5-NOT-02a): the thrown transport failure is
        // recorded AND rethrown typed (the processor's retry budget) —
        // the pre-fix lane pinned the swallowed posture this batch removes.
        try {
            $handler->handle($this->replayed('finance.payout_requested', ['creator_id' => 7]));
            $this->fail('The transport exception must reach the drain as the typed EmailTransportFailed.');
        } catch (EmailTransportFailed $typed) {
            $this->assertSame('SMTP connection refused', $typed->getMessage());
            $this->assertSame($email->exception, $typed->getPrevious());
        }

        $attempt = $this->lastAttempt();

        $this->assertNotNull($attempt);
        $this->assertSame(AttemptStatus::Failed, $attempt->status);
        $this->assertSame('SMTP connection refused', $attempt->error);
    }

    public function testLiveNonReplayedEventsAreIgnoredEntirely(): void
    {
        $email = new SpyEmail();

        $live = new class () extends DomainEvent {
            public function eventName(): string
            {
                return 'order.created';
            }

            public function aggregateId(): int|string
            {
                return 1;
            }

            public function payload(): array
            {
                return ['buyer_id' => 42];
            }
        };

        $this->handler($email)->handle($live);

        $this->assertCount(0, $email->sent);
        $this->assertCount(0, $this->attempts->listForOutboxEvent(0));
    }

    // ----------------------------------------------------------------
    // PM5-REM-02 (PM-AUD-05 PM5-NOT-02): the email subscriber is an
    // idempotent consumer — a prior `sent` attempt for the outbox row
    // dedupes the send; a transport failure reaches the processor's
    // budget as the TYPED EmailTransportFailed.
    // ----------------------------------------------------------------

    public function testARedeliveredRowWithASentAttemptSendsNothing(): void
    {
        // The outbox row was already drained once and the email SENT — the
        // at-least-once drain redelivers (a lease overrun / crash recovery
        // re-scan) and the subscriber must NOT send again.
        $this->attempts->insert(new NotificationAttempt(
            id: null,
            outboxEventId: 5,
            recipient: 'buyer42@example.test',
            status: AttemptStatus::Sent,
            templateKey: 'email.payment_confirmation',
            channel: 'email',
            providerStatus: null,
            error: null,
            createdAt: '2026-12-18 12:00:00',
        ));

        $email = new SpyEmail();

        $this->handler($email)->handle($this->replayed('payment.succeeded', ['buyer_id' => 42]));

        $this->assertCount(0, $email->sent, 'A redelivered row with a prior sent attempt sends NOTHING.');
        $this->assertCount(1, $this->attempts->listForOutboxEvent(5), 'The dedupe records no new attempt row.');
    }

    public function testATransportFailureRecordsTheAttemptAndThrowsTyped(): void
    {
        $email       = new SpyEmail();
        $email->exception = new RuntimeException('SMTP connection refused');

        $handler = $this->handler($email);

        try {
            $handler->handle($this->replayed('finance.payout_requested', ['creator_id' => 7]));
            self::fail('The transport failure must reach the drain as the typed EmailTransportFailed.');
        } catch (EmailTransportFailed $typed) {
            self::assertSame(5, $typed->outboxEventId);
            self::assertSame('SMTP connection refused', $typed->getMessage());
            self::assertSame($email->exception, $typed->getPrevious(), 'The transport cause rides the typed failure.');
        }

        // The failure is still RECORDED as an attempt row (the operator's
        // delivery log) before the typed rethrow.
        $attempt = $this->lastAttempt();

        $this->assertNotNull($attempt);
        $this->assertSame(AttemptStatus::Failed, $attempt->status);
        $this->assertSame('SMTP connection refused', $attempt->error);
    }

    // --------------------------------------------------------------------
    // Helpers
    // --------------------------------------------------------------------

    private function handler(
        SpyEmail $email,
        ?FakeUserQuery $users = null,
        ?InMemoryTemplateRepository $templates = null,
    ): DispatchEmailNotification {
        return new DispatchEmailNotification(
            $templates ?? new InMemoryTemplateRepository(),
            $this->attempts,
            $users ?? FakeUserQuery::withEmails([42 => 'buyer42@example.test', 7 => 'creator7@example.test']),
            $email,
            new FixedClock(),
            new StubOrderRecipientQuery(),
        );
    }

    private function replayed(string $eventName, array $payload): ReplayedDomainEvent
    {
        return new ReplayedDomainEvent(
            outboxEventId: 5,
            replayName: $eventName,
            replayAggregateId: '1001',
            replayPayload: $payload,
            schemaVersion: 1,
            occurredAt: new DateTimeImmutable('2026-12-18 12:00:00'),
        );
    }

    private function lastAttempt(): ?\Modules\Notification\Domain\Entities\NotificationAttempt
    {
        $attempts = $this->attempts->listForOutboxEvent(5);

        return $attempts === [] ? null : $attempts[count($attempts) - 1];
    }
}
