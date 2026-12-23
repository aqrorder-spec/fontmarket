<?php

declare(strict_types=1);

namespace Modules\Delivery\Domain\Contracts;

use Modules\Delivery\Domain\Entities\DownloadGrant;

/**
 * Repository contract for the `download_grants` table (STR-008; PRD §10.3).
 *
 * Grants are append-only inserts followed by TransitionGuard-guarded
 * status mutations (markRedeemed/markExpired); the counting + window reads
 * back the application-layer attempt policy (limits live server-side,
 * never in the client — PRD §6.8).
 *
 * Frozen surface: adding methods later is backward-compatible; changing
 * these signatures is not.
 *
 * @covers STR-008
 */
interface DownloadGrantRepositoryInterface
{
    public function find(int $id): ?DownloadGrant;

    /** Public-ref lookup (redemption + presentation). */
    public function findByRef(string $grantRef): ?DownloadGrant;

    /**
     * Insert a new issued grant; returns the stored entity (id + clock
     * timestamps assigned).
     */
    public function insert(DownloadGrant $grant): DownloadGrant;

    /**
     * issued -> redeemed transition persistence — an ATOMIC redemption
     * (audit DEL-001, wave 3): the UPDATE is conditional on `status =
     * 'issued'`; zero affected rows -> false, a parallel redemption (or
     * the lazy expiry) already moved the grant and the caller surfaces
     * the typed transition failure. Guarded upstream by the caller.
     *
     * @return bool true when this call moved the grant
     */
    public function markRedeemed(int $id, \DateTimeImmutable $at): bool;

    /**
     * issued -> expired transition persistence — the same conditional
     * discipline (a redemption that landed first is never overwritten by
     * the lazy expiry sweep).
     *
     * @return bool true when this call moved the grant
     */
    public function markExpired(int $id, \DateTimeImmutable $at): bool;

    /**
     * Attempt-policy read: grants issued for the entitlement since the
     * cutoff (every issuance consumed budget; admin-revoked rows do not
     * charge the buyer's window).
     */
    public function countIssuedSince(int $entitlementId, \DateTimeImmutable $since): int;

    /**
     * Still-issued grants whose TTL already elapsed at $at (the
     * delivery:expire-grants sweep window).
     *
     * @return list<DownloadGrant>
     */
    public function listExpired(\DateTimeImmutable $at, int $limit): array;

    /**
     * The buyer's newest still-issued grant for an entitlement — the
     * redemption-flow anchor for the proxied stream surface (the route is
     * keyed by entitlement + session-scoped actor, never by grant ref:
     * knowing a ref is not enough — invariant 8).
     */
    public function latestActiveForBuyer(int $entitlementId, int $buyerId): ?DownloadGrant;

    /**
     * Buyer-scoped grant history for one entitlement (newest first).
     *
     * @return list<DownloadGrant>
     */
    public function listForBuyerEntitlement(int $buyerId, int $entitlementId, int $limit = 50): array;
}
