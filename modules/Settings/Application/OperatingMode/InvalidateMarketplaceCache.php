<?php

declare(strict_types=1);

namespace Modules\Settings\Application\OperatingMode;

use Common\Cache\CacheAside;
use Common\Cache\CacheNamespaces;
use Common\Events\DomainEvent;

/**
 * The marketplace cache-invalidation consumer (MOM-07 — the SSOT §10
 * "Versioned events through the existing transactional outbox ... the
 * consumers are idempotent and reject stale/out-of-order versions"):
 * subscribed to the two configuration events on the kernel
 * EventDispatcher (the OutboxProcessor replays them under their original
 * event names post-commit).
 *
 *   - duplicate event (A-12): the generation bump is IDEMPOTENT — a
 *     second dispatch re-bumps harmlessly, no exception, no duplicate
 *     side effects;
 *   - stale/out-of-order (A-13): the payload's version is compared
 *     against the LIVE active version (an authoritative UNCACHED read):
 *     a stale event (payload version < live) logs and no-ops — the
 *     newer event (or the write path's own post-commit bump) already
 *     invalidated; equal/greater bumps.
 *
 * @covers MOM-07
 */
final class InvalidateMarketplaceCache
{
    public function __invoke(DomainEvent $event): void
    {
        $payload = $event->payload();
        $marketplaceSettingId = (int) ($payload['marketplace_setting_id'] ?? 0);
        $payloadVersion = (int) ($payload['version'] ?? 0);

        // The authoritative live version (UNCACHED read — the consumer
        // must never trust the cache it invalidates).
        $live = db()->table('marketplace_settings')
            ->select('active_config_version')
            ->where('id', $marketplaceSettingId)
            ->get()
            ->getRowArray();
        $liveVersion = (int) ($live['active_config_version'] ?? 0);

        if ($payloadVersion !== 0 && $payloadVersion < $liveVersion) {
            // Stale/out-of-order event: the live state is newer — the
            // newer event (or the write path) already invalidated. Log
            // and no-op (idempotent convergence on the live state).
            log_message('info', '[marketplace] stale cache-invalidation event skipped: payload v{p} < live v{l}', [
                'p' => $payloadVersion,
                'l' => $liveVersion,
            ]);

            return;
        }

        CacheAside::invalidate(CacheNamespaces::MARKETPLACE);
    }
}
