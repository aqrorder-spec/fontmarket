<?php

declare(strict_types=1);

namespace Modules\Search\Config;

use Common\Events\DomainEvent;
use Modules\Search\Application\Contracts\SearchQueryInterface;
use Modules\Search\Domain\Contracts\SearchAdapterInterface;
use Modules\Search\Infrastructure\DatabaseProvider;
use Throwable;

/**
 * Search module service registration (SRC-001..005), invoked once at
 * pre_system by app/Config/Services::registerModules().
 *
 * register() may only register shared services/factories and subscribe
 * handlers on service('eventDispatcher') (Identity-module pattern).
 *
 * Domain-event subscriptions (PRD §8.3/§8.4 — projection refresh flow):
 *   catalog.product_published → refreshProjection (visibility enters)
 * `catalog.product_approved` is intentionally NOT subscribed: an approved
 * product is not yet searchable (published supersedes). RECONCILED
 * 2026-12-18: the Catalog module currently emits only
 * product_submitted_for_review / product_approved / product_published —
 * there is NO product_archived event in the PRD example set, so no
 * archive subscription exists (live-table projection makes all refresh
 * markers no-ops anyway; re-add when a real engine lands).
 *
 * Event-name/payload contract (Catalog module reconciliation point):
 *   name: 'catalog.product_published' (module.entity_action convention,
 *         mirrors creator.application_approved)
 *   payload: ['product_id' => int, ...]
 *
 * @covers SRC-001 SRC-004 SRC-005
 */
final class Services
{
    /** @var array<string, \Closure(): object> lazy factories by service name */
    private static array $factories = [];

    /** @var array<string, object> resolved shared instances */
    private static array $shared = [];

    public static function register(): void
    {
        self::factory(
            'searchAdapter',
            static fn (): SearchAdapterInterface
                => DatabaseProvider::searchAdapter(),
        );

        self::factory(
            'searchQuery',
            static fn (): SearchQueryInterface
                => DatabaseProvider::searchQuery(),
        );

        // ------------------------------------------------------------
        // Catalog domain-event subscriptions (projection refresh markers)
        // ------------------------------------------------------------

        $refreshHandler = static function (DomainEvent $event): void {
            $payload    = $event->payload();
            $productId  = (int) ($payload['product_id'] ?? 0);

            if ($productId <= 0) {
                log_message('error', '[search] catalog product event without product_id (dropped).');

                return;
            }

            try {
                // MVP: documented no-op marker (live-table projection);
                // a dedicated engine adapter turns this into re-index work.
                self::searchAdapter()->refreshProjection($productId);
            } catch (Throwable $failure) {
                // Never break the dispatching (Catalog) module; eventual
                // consistency is reconciled by indexing-lag monitoring
                // (PRD §16 risk register) once an engine exists.
                log_message(
                    'error',
                    '[search] projection refresh failed for product#{id}: {msg}',
                    ['id' => $productId, 'msg' => $failure->getMessage()],
                );
            }
        };

        service('eventDispatcher')->subscribe('catalog.product_published', $refreshHandler);
    }

    // ----------------------------------------------------------------
    // Module services (lazy factories; CI4 'services' alias resolves
    // service('searchAdapter') / service('searchQuery') here)
    // ----------------------------------------------------------------

    public static function searchAdapter(bool $fresh = false): SearchAdapterInterface
    {
        return self::resolve('searchAdapter', SearchAdapterInterface::class, $fresh);
    }

    /**
     * Cross-module search read contract (PRD §8.3; REA-MAP "SearchQuery").
     */
    public static function searchQuery(bool $fresh = false): SearchQueryInterface
    {
        return self::resolve('searchQuery', SearchQueryInterface::class, $fresh);
    }

    // ----------------------------------------------------------------

    private static function factory(string $name, \Closure $make): void
    {
        self::$factories[$name] = $make;
    }

    private static function resolve(string $name, string $expected, bool $fresh): object
    {
        if ($fresh) {
            unset(self::$shared[$name]);
        }

        if (! isset(self::$shared[$name])) {
            $make = self::$factories[$name] ?? null;

            if ($make === null) {
                throw new \RuntimeException(sprintf('Service "%s" is not registered.', $name));
            }

            self::$shared[$name] = $make();
        }

        $service = self::$shared[$name];

        if (! $service instanceof $expected) {
            throw new \RuntimeException(sprintf('Service "%s" does not implement %s.', $name, $expected));
        }

        return $service;
    }
}
