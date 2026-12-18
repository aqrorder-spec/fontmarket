<?php

declare(strict_types=1);

namespace Modules\Order\Config;

use Modules\Order\Domain\ValueObjects\OrderNumber;

/**
 * Validation/rule constants for the Order module (PAY-001; CHK-003/004).
 *
 * Plain module-local config class (NOT a CI4 config() file — those live in
 * app/Config per the shared-file hard rule; mirrors Asset's AssetRules
 * pattern). Domain value objects keep their own canonical shapes; this
 * class re-exports the storage-level bounds for validation surfaces and
 * the expiry scheduler.
 *
 * @covers PAY-001 CHK-004
 */
final class OrderRules
{
    /**
     * Payment window in seconds before a pending_payment order expires
     * (the order:expire scheduler cutoff). TBD (PRD-silent on the exact
     * window; 24h placeholder until Product Owner ratification).
     */
    public const PAYMENT_WINDOW_SECONDS = 86400;

    /**
     * Order status column length (VARCHAR(32) in the orders schema —
     * pending_payment is the longest case at 15 chars, headroom to 32).
     */
    public const STATUS_MAX_LENGTH = 32;

    /**
     * Order number column length ("FM-" + 22 base62 chars = 25; VARCHAR(30)
     * leaves room for future reference schemes).
     */
    public const ORDER_NUMBER_MAX_LENGTH = 30;

    /**
     * Canonical order-number format (re-exported from the value object —
     * single source of truth is Modules\Order\Domain\ValueObjects\OrderNumber).
     *
     * @var non-empty-string
     */
    public const ORDER_NUMBER_PATTERN = OrderNumber::PATTERN;

    /**
     * Idempotency key column length (VARCHAR(191), UNIQUE — CHK-004).
     */
    public const IDEMPOTENCY_KEY_MAX_LENGTH = 191;
}
