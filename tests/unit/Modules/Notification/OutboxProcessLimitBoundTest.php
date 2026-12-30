<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Notification;

use Modules\Notification\Commands\OutboxProcessCommand;
use Modules\Notification\Config\NotificationRules;
use Tests\Support\TestCase;

/**
 * PM-RIDER-01 (PM-AUD-05 §1.6d, 2026-12-30): the manual drain limit is
 * BOUNDED — `spark outbox:process 999999999` previously passed any (int)
 * value through with no ceiling; the clamp resolves the scheduled default
 * for zero/negative/absent input and caps manual input at
 * OUTBOX_BATCH_MAX.
 *
 * @covers PM5-NOT-05
 */
final class OutboxProcessLimitBoundTest extends TestCase
{
    public function testAManualLimitIsClampedToTheBatchMax(): void
    {
        self::assertSame(NotificationRules::OUTBOX_BATCH_MAX, OutboxProcessCommand::boundedLimit(999_999_999));
        self::assertSame(NotificationRules::OUTBOX_BATCH_MAX, OutboxProcessCommand::boundedLimit(1000));
    }

    public function testAValidManualLimitPassesThroughUnchanged(): void
    {
        self::assertSame(10, OutboxProcessCommand::boundedLimit(10));
        self::assertSame(1, OutboxProcessCommand::boundedLimit(1));
    }

    public function testAbsentOrInvalidInputResolvesTheScheduledDefault(): void
    {
        self::assertSame(NotificationRules::OUTBOX_BATCH, OutboxProcessCommand::boundedLimit(0));
        self::assertSame(NotificationRules::OUTBOX_BATCH, OutboxProcessCommand::boundedLimit(-5));
    }
}
