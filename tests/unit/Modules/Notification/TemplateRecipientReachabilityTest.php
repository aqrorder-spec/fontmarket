<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Notification;

use Common\Events\DomainEvent;
use Modules\Catalog\Domain\Events\ProductSubmittedForReview;
use Modules\Creator\Domain\Events\CreatorApproved;
use Modules\Finance\Domain\Events\PayoutCompleted;
use Modules\Finance\Domain\Events\PayoutRequested;
use Modules\License\Domain\Events\LicenseEntitlementGranted;
use Modules\Notification\Application\Commands\DispatchEmailNotification;
use Modules\Notification\Application\ReplayedDomainEvent;
use Modules\Notification\Config\NotificationRules;
use Modules\Notification\Domain\Entities\OutboxEvent;
use Modules\Order\Domain\Events\OrderCreated;
use Modules\Payment\Domain\Events\PaymentSucceeded;
use Modules\Payment\Domain\Events\RefundProcessed;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Notification\FakeUserQuery;
use Tests\Support\Notification\FixedClock;
use Tests\Support\Notification\InMemoryAttemptRepository;
use Tests\Support\Notification\InMemoryTemplateRepository;
use Tests\Support\Notification\SpyEmail;
use Tests\Support\Notification\StubOrderRecipientQuery;
use Tests\Support\TestCase;

/**
 * PM5-REM-01 (PM-AUD-05 finding PM5-NOT-03, 2026-12-29): every event in the
 * MAP must be able to REACH the mail transport with the payload its REAL
 * emitter class produces. The recipient is resolved from the payload — a
 * mapped event whose payload carries no recipient (directly, or through its
 * order) is `skipped` on every delivery, forever, while the handler's unit
 * lanes (which fabricate payloads) stay green. The PM-AUD-05 probe found two
 * such events (`payment.succeeded`, `finance.refund_processed`); this lane
 * iterates the map with the real event classes so the third cannot land.
 *
 * @covers PM5-NOT-03
 */
final class TemplateRecipientReachabilityTest extends TestCase
{
    private InMemoryAttemptRepository $attempts;

    protected function setUp(): void
    {
        parent::setUp();

        $this->attempts = new InMemoryAttemptRepository();
    }

    /** @return array<string, array{0: DomainEvent}> */
    public static function mappedEvents(): array
    {
        return [
            'order.created'                       => [new OrderCreated(11, 42, 'USD', 12500)],
            'payment.succeeded'                   => [new PaymentSucceeded(11, 'ATT-1', 'paypal', 12500, 'USD')],
            'license.entitlement_granted'         => [new LicenseEntitlementGranted(9001, 11, 42, 55)],
            'creator.application_approved'        => [new CreatorApproved(3, 42)],
            'catalog.product_submitted_for_review' => [new ProductSubmittedForReview(55, 42, 1)],
            'finance.refund_processed'            => [new RefundProcessed('RF-1', 11, 12500, 'USD')],
            'finance.payout_requested'            => [new PayoutRequested('PO-1', 42, 12500, 'USD')],
            'finance.payout_completed'            => [new PayoutCompleted('PO-1', 42, 12500, 'USD', 'PR-1')],
        ];
    }

    #[DataProvider('mappedEvents')]
    public function testEveryMappedEventReachesTheMailTransportWithItsRealPayload(DomainEvent $event): void
    {
        self::assertArrayHasKey($event->eventName(), NotificationRules::MAP, 'The provider mirrors the MAP.');

        $email = new SpyEmail();

        $this->handler($email)->handle(ReplayedDomainEvent::fromOutboxEvent(new OutboxEvent(
            5,
            'OE-MAP-' . $event->eventName(),
            $event->eventName(),
            (string) $event->aggregateId(),
            '2026-12-29 12:00:00',
            'Probe',
            1,
            $event->payload(),
        )));

        self::assertCount(
            1,
            $email->sent,
            sprintf('%s never reaches the mail transport with its real payload — last attempt: %s', $event->eventName(), $this->lastAttempt()),
        );
    }

    private function handler(SpyEmail $email): DispatchEmailNotification
    {
        return new DispatchEmailNotification(
            new InMemoryTemplateRepository(),
            $this->attempts,
            FakeUserQuery::withEmails([42 => 'buyer42@example.test']),
            $email,
            new FixedClock(),
            new StubOrderRecipientQuery([11 => 42]), // the order-derived events' addressee
        );
    }

    private function lastAttempt(): string
    {
        $attempts = $this->attempts->listForOutboxEvent(5);

        if ($attempts === []) {
            return '(none recorded)';
        }

        $last = $attempts[count($attempts) - 1];

        return $last->status->value . ' ' . ($last->error ?? '');
    }
}
