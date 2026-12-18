<?php

declare(strict_types=1);

namespace Modules\Delivery\Config;

/**
 * Delivery module policy constants (STR-008/STR-009; PRD §6.8).
 *
 * Every value the PRD leaves silent is marked TBD in place so the
 * business owner can tune delivery policy without code archaeology — the
 * application layer reads these constants only (limits NEVER live in the
 * client or in URLs — PRD §6.8 download cautions).
 *
 * @covers STR-008 STR-009
 */
final class DeliveryRules
{
    /**
     * Short TTL for issued temporary access (PRD §6.8 "Gunakan TTL singkat
     * berdasarkan jenis asset dan kebutuhan UX"). 5 minutes is the module
     * default, mirroring Modules\Asset\Config\AssetRules; per-asset-class
     * TTLs are TBD policy per PRD §6.8 (PRD-silent).
     */
    public const DOWNLOAD_TTL_SECONDS = 300;

    /**
     * Download attempt limit per entitlement per rolling 24h window
     * (application-layer policy; -1 = uncapped). TBD Marketplace
     * .downloadAttemptLimit (PRD §13.2) — flip to a positive int once
     * the marketplace policy lands.
     */
    public const DOWNLOAD_ATTEMPT_LIMIT = -1;

    /**
     * Byte guard for the proxied (app-mediated) stream posture — the
     * server must not ferry unbounded objects through the request worker.
     * TBD 50MB guard; presigned delivery has no such limit (the edge
     * serves the bytes).
     */
    public const PROXIED_MAX_BYTES = 52428800;
}
