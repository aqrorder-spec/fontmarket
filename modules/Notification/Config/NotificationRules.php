<?php

declare(strict_types=1);

namespace Modules\Notification\Config;

/**
 * Notification module policy constants (PRD §6.13; PRD-silent values are
 * marked TBD in place — tuning happens at the owner install gate).
 *
 * Outbox drain behavior:
 *   OUTBOX_MAX_ATTEMPTS     — delivery tries before a row goes 'failed'
 *                             (terminal). Retries 1..4 re-queue the row.
 *   OUTBOX_BATCH             — rows per drain pass (default of process()).
 *   BACKOFF_BASE_SECONDS     — next_attempt_at = now + base^attempts
 *                             (2^1=2s, 2^2=4s, 2^3=8s, 2^4=16s).
 *   PROCESSING_LEASE_SECONDS — TBD (PRD silent): crash-recovery lease stamped
 *                             as next_attempt_at while a row is 'processing';
 *                             a drain that dies mid-flight leaves the row
 *                             reclaimable after the lease elapses (drain is
 *                             idempotent, so re-processing is safe).
 *
 * MAP — event name → template key for email dispatch. Explicit list; the
 * module subscribes each key directly on the EventDispatcher (no wildcard).
 */
final class NotificationRules
{
    public const OUTBOX_MAX_ATTEMPTS     = 5;
    public const OUTBOX_BATCH            = 50;

    /**
     * PM-RIDER-01 (PM-AUD-05 §1.6d, 2026-12-30): the hard ceiling for a
     * manual `spark outbox:process <limit>` — the (int) cast accepted any
     * value (999999999) with no bound. The scheduled default stays
     * OUTBOX_BATCH; the CLI's upper bound is THIS.
     */
    public const OUTBOX_BATCH_MAX        = 1000;
    public const BACKOFF_BASE_SECONDS    = 2;
    public const PROCESSING_LEASE_SECONDS = 300;

    /**
     * Event name → email template key (both sides of every entry are frozen
     * cross-module contracts — the emitting modules and this module must
     * agree on these exact strings).
     *
     * @var array<string, string>
     */
    public const MAP = [
        'order.created'                         => 'email.order_receipt',
        'payment.succeeded'                     => 'email.payment_confirmation',
        'license.entitlement_granted'           => 'email.download_ready',
        'creator.application_approved'          => 'email.creator_status',
        'catalog.product_submitted_for_review'  => 'email.product_moderation',
        'finance.refund_processed'              => 'email.refund_update',
        'finance.payout_requested'              => 'email.payout_update',
        'finance.payout_completed'              => 'email.payout_update',
    ];

    /**
     * Template keys the module expects to exist (rendered through the neutral
     * code fallback until an administrator saves real content — DEC-013).
     *
     * @return list<string>
     */
    public static function templateKeys(): array
    {
        return array_values(array_unique(self::MAP));
    }

    private function __construct()
    {
    }
}
