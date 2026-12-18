<?php

declare(strict_types=1);

namespace Modules\Asset\Application\Contracts;

/**
 * Cross-module read seam for the download lifecycle (STR-008/STR-009 —
 * seam ONLY; the Delivery module implements this interface when it lands,
 * PRD §8.3 "perubahan state lintas modul melalui Application Contract").
 *
 * === Download lifecycle (PRD §6.8) =====================================
 *
 *   request -> authenticate -> authorize entitlement -> evaluate policy
 *           -> issue temporary access -> record result
 *
 *  1. request         — the Delivery/Account module receives the buyer's
 *                       request for an asset version.
 *  2. authenticate    — the ActorContext snapshot (never trust the client).
 *  3. authorize       — THIS seam: an ACTIVE entitlement covering the asset
 *                       version must exist. Requests WITHOUT entitlement are
 *                       DENIED AND RECORDED (STR-008 acceptance).
 *  4. evaluate policy — license policy snapshot effects (expiry, download
 *                       limits, device seats, ...). Download limits are an
 *                       APPLICATION-LAYER concern: the grant/limit counters
 *                       live server-side and are decremented here — never
 *                       in the client, never in the URL.
 *  5. issue temporary access — short-TTL presigned URL (see cautions below)
 *                       or a proxied stream through the Delivery module.
 *  6. record result   — entitlement id, asset version, timestamp, result,
 *                       and reasonable risk metadata (STR-009 minimum data)
 *                       into download_grants/download_events (Delivery's
 *                       tables, PRD §10.3).
 *
 * === Presigned URL cautions (PRD §6.8, verbatim intent) ==============
 *
 *  - A presigned URL is a BEARER credential: valid until expiry, reusable
 *    any number of times BEFORE expiry. Never claim a plain presigned URL
 *    is a one-time URL.
 *  - Use a SHORT TTL appropriate to the asset class and UX need. Exact
 *    per-class TTLs are PRD-silent — see Modules\Asset\Config\AssetRules
 *    DOWNLOAD_TTL_SECONDS + NEEDS_REVIEW.
 *  - Object keys and permissions stay SERVER-HELD: the browser is never
 *    trusted to supply a key; the server resolves entitlement -> version
 *    -> object key.
 *  - Record every grant/attempt and enforce limits at the application
 *    layer, not at the edge.
 *  - If the business needs strict one-time or revocable delivery, use a
 *    delivery mechanism that validates EACH request (download proxy or
 *    signed edge token with matching policy), per PRD recommendation —
 *    that mechanism belongs to the Delivery module, not to this seam.
 *
 * The Asset module's RequestAssetDownload command consumes this seam as
 * the authorization step; the Delivery module provides the implementation
 * backed by the entitlements table (License module, PRD §10.3).
 *
 * @covers STR-008 STR-009
 */
interface EntitlementQueryInterface
{
    /**
     * Authorization + policy evaluation for one download request.
     *
     * The returned DownloadDecision carries:
     *   - allowed: false + reason when no entitlement covers the version,
     *     the entitlement is expired, or policy (limits/seats) denies it
     *     (STR-008: the caller must record the denial);
     *   - allowed: true + entitlement id + remaining grant budget when the
     *     request may proceed to temporary-access issuance.
     */
    public function authorizeDownload(int $userId, int $assetVersionId): \Modules\Asset\Application\DTO\DownloadDecision;
}
