<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Notification;

use Modules\Notification\Config\NotificationRules;
use Tests\Support\TestCase;

/**
 * Event → template key mapping contract: every MAP entry is a well-formed
 * pair, and the map covers exactly the documented notification set (frozen
 * cross-module event-name contracts).
 *
 * @covers \Modules\Notification\Config\NotificationRules::MAP
 */
final class TemplateMappingTest extends TestCase
{
    public function testEveryMapEntryHasATemplateKey(): void
    {
        foreach (NotificationRules::MAP as $eventName => $templateKey) {
            $this->assertNotSame('', $eventName, 'event names must not be empty');
            $this->assertStringContainsString('.', $eventName, 'event names follow module.entity_action');
            $this->assertNotSame('', $templateKey, sprintf('"%s" must map to a template key', $eventName));
            $this->assertStringStartsWith('email.', $templateKey, sprintf('"%s" maps to "%s" which is not an email template key', $eventName, $templateKey));
            $this->assertMatchesRegularExpression('/^[a-z0-9]+(\.[a-z0-9_-]+)+$/', $templateKey, sprintf('"%s" is not a valid template key', $templateKey));
        }
    }

    public function testMapCoversTheDocumentedNotificationSet(): void
    {
        $this->assertSame(
            [
                'order.created',
                'payment.succeeded',
                'license.entitlement_granted',
                'creator.application_approved',
                'catalog.product_submitted_for_review',
                'finance.refund_processed',
                'finance.payout_requested',
                'finance.payout_completed',
            ],
            array_keys(NotificationRules::MAP),
        );
    }

    public function testPayoutEventsShareThePayoutUpdateTemplate(): void
    {
        $this->assertSame('email.payout_update', NotificationRules::MAP['finance.payout_requested']);
        $this->assertSame('email.payout_update', NotificationRules::MAP['finance.payout_completed']);
    }

    public function testTemplateKeysHelperYieldsTheUniqueKeySet(): void
    {
        $this->assertSame(
            [
                'email.order_receipt',
                'email.payment_confirmation',
                'email.download_ready',
                'email.creator_status',
                'email.product_moderation',
                'email.refund_update',
                'email.payout_update',
            ],
            NotificationRules::templateKeys(),
        );
    }
}
