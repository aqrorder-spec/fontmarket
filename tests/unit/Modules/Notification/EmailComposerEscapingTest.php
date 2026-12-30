<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Notification;

use DateTimeImmutable;
use Modules\Notification\Application\EmailComposer;
use Modules\Notification\Application\ReplayedDomainEvent;
use Modules\Notification\Domain\Entities\NotificationTemplate;
use Tests\Support\Notification\InMemoryTemplateRepository;
use Tests\Support\TestCase;

/**
 * PM-RIDER-01 (PM-AUD-05 §1.6a, 2026-12-30): the composer escapes token
 * values at the sink — payload bytes can never reach a rendered subject or
 * HTML body raw (before this fix any future string payload field was an
 * HTML-injection hazard by default; today only operator-controlled refs
 * reach the map, which is why the class was P4).
 *
 * @covers PM5-NOT-05 NOT-003
 */
final class EmailComposerEscapingTest extends TestCase
{
    public function testTokenValuesAreHtmlEscapedAtTheComposer(): void
    {
        $tokens = EmailComposer::tokens(
            'order.created',
            '11',
            [
                'order_id' => 11,
                'note'     => '<script>alert(1)</script>',
                'amp'      => 'Tom & Jerry "quoted"',
            ],
        );

        self::assertSame('&lt;script&gt;alert(1)&lt;/script&gt;', $tokens['{note}'], 'The hostile payload value arrives escaped.');
        self::assertSame('Tom &amp; Jerry &quot;quoted&quot;', $tokens['{amp}'], 'Ampersands and quotes are escaped too.');
        self::assertSame('order.created', $tokens['{event_name}'], 'The event name rides escaped (no special characters here).');
        self::assertSame('11', $tokens['{aggregate_id}']);
    }

    public function testARenderedTemplateCarriesEscapedPayloadValuesNeverRaw(): void
    {
        $templates = new InMemoryTemplateRepository();

        $templates->insert(new NotificationTemplate(
            null,
            'email.order_receipt',
            'Order receipt',
            'Your order {order_id} — note: {note}',
            '<p>Order {order_id}</p><p>Note: {note}</p>',
            1,
            true,
        ));

        $event = new ReplayedDomainEvent(
            5,
            'order.created',
            '11',
            ['order_id' => 11, 'note' => '<img src=x onerror=alert(1)>'],
            1,
            new DateTimeImmutable('2026-12-30 09:00:00'),
        );

        [$subject, $body] = EmailComposer::compose($templates, 'email.order_receipt', $event);

        self::assertStringNotContainsString('<img', $subject, 'The raw payload bytes never reach the subject.');
        self::assertStringNotContainsString('<img', $body, 'The raw payload bytes never reach the HTML body.');
        self::assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $subject, 'The escaped form rides the subject token.');
        self::assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $body, 'The escaped form rides the body token.');
    }

    public function testTheNeutralFallbackStaysEscaped(): void
    {
        $event = new ReplayedDomainEvent(
            5,
            'order.created<script>',
            '11',
            [],
            1,
            new DateTimeImmutable('2026-12-30 09:00:00'),
        );

        [$subject, $body] = EmailComposer::compose(new InMemoryTemplateRepository(), 'email.order_receipt', $event);

        self::assertStringNotContainsString('<script', $body, 'The neutral fallback keeps escaping the event name.');
        self::assertStringContainsString('order.created&lt;script&gt;', $body, 'The escaped event name is present.');
        self::assertSame('Notification: order.created<script>', $subject, 'The neutral SUBJECT stays raw (the same string the pre-existing fallback produced — the fallback subject was never an HTML sink).');
    }
}
