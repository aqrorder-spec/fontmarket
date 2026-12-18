<?php

declare(strict_types=1);

namespace Modules\Analytics\Config;

/**
 * Analytics module policy constants (PRD §6.12 ANA; REA-MAP §3 module 16).
 *
 * The module is a pure sink: domain events published through the kernel
 * EventDispatcher are mapped to PRD §6.12 analytics event names and
 * appended to analytics_events (append-only; no state machine).
 *
 * Coverage of the PRD §6.12 minimum analytics names:
 *   - derived today (wildcard subscription + NAME_MAP/passthrough):
 *       catalog.search_performed, checkout.started, payment.succeeded,
 *       payment.failed, order.fulfilled, delivery.download_requested,
 *       delivery.download_succeeded, creator.product_submitted,
 *       moderation.product_approved
 *   - NOT derivable from current domain events (NOT_DERIVABLE gap list;
 *     wave-6 wires them at the read paths through
 *     AnalyticsRecorderInterface):
 *       catalog.product_viewed, catalog.specimen_interacted,
 *       cart.item_added, moderation.product_rejected,
 *       delivery.download_failed
 *
 * @covers ANA-001 ANA-002
 */
final class AnalyticsRules
{
    /**
     * Row retention window in days. TBD (PRD silent): 365 is a
     * conservative default; the owner may shorten/lengthen at install.
     */
    public const RETENTION_DAYS = 365;

    /**
     * Fraction of record() calls persisted (0.0..1.0). TBD (PRD silent):
     * shipped at 1.0 (record all); no sampling logic is enforced while
     * the rate is 1.0.
     */
    public const SAMPLE_RATE = 1.0;

    /**
     * Domain event name → PRD §6.12 analytics event name.
     *
     * Identity entries document §6.12 names whose domain spelling already
     * matches; rename entries document the translation cases. Names not
     * listed here pass through unchanged (default policy).
     *
     * @var array<string, string>
     */
    public const NAME_MAP = [
        // Identity entries (documented for the §6.12 coverage proof)
        'order.fulfilled'                      => 'order.fulfilled',
        'payment.succeeded'                    => 'payment.succeeded',
        'delivery.download_requested'         => 'delivery.download_requested',
        // Renames (domain name → §6.12 analytics name)
        'delivery.download_completed'         => 'delivery.download_succeeded',
        'catalog.product_submitted_for_review' => 'creator.product_submitted',
        'catalog.product_approved'            => 'moderation.product_approved',
    ];

    /**
     * Domain event names recorded as-is (default passthrough policy).
     * Listed explicitly so the §6.12 coverage test can prove reachability
     * of every minimum name. Reconciled 2026-12-18 against the events the
     * modules emit today (the Domain README keeps the full catalogue).
     *
     * @var list<string>
     */
    public const PASSTHROUGH_NAMES = [
        'order.created',
        'order.paid',
        'order.cancelled',
        'order.expired',
        'payment.failed',
        'payment.initiated',
        'checkout.started',
        'checkout.confirmed',
        'license.entitlement_granted',
        'catalog.product_published',
        'catalog.search_performed', // Search's SearchPerformed event (NAME const)
        'creator.application_submitted',
        'creator.application_approved',
        'asset.uploaded',
        'asset.validation_passed',
        'finance.payout_requested',
        'finance.payout_completed',
        'finance.refund_processed',
        'finance.refund_approved',
    ];

    /**
     * PRD §6.12 minimum required analytics event names (authoritative).
     *
     * @var list<string>
     */
    public const PRD_MINIMUM_NAMES = [
        'catalog.product_viewed',
        'catalog.search_performed',
        'catalog.specimen_interacted',
        'cart.item_added',
        'checkout.started',
        'payment.succeeded',
        'payment.failed',
        'order.fulfilled',
        'delivery.download_requested',
        'delivery.download_succeeded',
        'delivery.download_failed',
        'creator.product_submitted',
        'moderation.product_approved',
        'moderation.product_rejected',
    ];

    /**
     * §6.12 minimum names NOT derivable from any domain event emitted
     * today (read-path / edge events with no committed fact). Wave-6
     * integration wires them through
     * Modules\Analytics\Application\Contracts\AnalyticsRecorderInterface
     * at the emitting read paths.
     *
     * @var list<string>
     */
    public const NOT_DERIVABLE = [
        'catalog.product_viewed',
        'catalog.specimen_interacted',
        'cart.item_added',
        'moderation.product_rejected',
        'delivery.download_failed',
    ];

    /**
     * Provenance fixes where the domain event prefix lies about the
     * emitting module (rows keep truthful source_module values).
     *
     * @var array<string, string>
     */
    private const SOURCE_MODULE_OVERRIDES = [
        'catalog.search_performed' => 'Search', // emitted by the Search module
        'finance.refund_processed' => 'Payment', // Payment emits finance.refund_*
        'finance.refund_approved'  => 'Payment',
    ];

    /**
     * Analytics event name for a domain event name (NAME_MAP, else
     * passthrough — the §6.12 default policy).
     */
    public static function analyticsNameFor(string $domainEventName): string
    {
        return self::NAME_MAP[$domainEventName] ?? $domainEventName;
    }

    /**
     * Emitting-module guess for a domain event name (prefix-derived;
     * NULL when the name carries no module prefix). Approximate by
     * design: only row metadata, never routing.
     */
    public static function sourceModuleFor(string $domainEventName): ?string
    {
        if (isset(self::SOURCE_MODULE_OVERRIDES[$domainEventName])) {
            return self::SOURCE_MODULE_OVERRIDES[$domainEventName];
        }

        $prefix = strstr($domainEventName, '.', true);

        return $prefix === false || $prefix === '' ? null : ucfirst($prefix);
    }
}
