<?php

declare(strict_types=1);

namespace Modules\Asset\Domain\Contracts;

use Modules\Asset\Domain\Entities\AssetPreviewDerivative;

/**
 * Preview derivative persistence seam (S3-M06 / AST-S3-09).
 *
 * One row per (asset_version_id, kind) — the unique key; insert() is
 * the first-write seam, update() is the recovery seam (unavailable ->
 * generated on a later healthy run, the SAME row).
 *
 * @covers S3-M06
 */
interface AssetPreviewDerivativeRepositoryInterface
{
    /** Insert a new derivative row (stamps created_at). */
    public function insert(AssetPreviewDerivative $derivative): AssetPreviewDerivative;

    /** Persist a recovery/fact update on an EXISTING row (stamps updated_at). */
    public function update(AssetPreviewDerivative $derivative): AssetPreviewDerivative;

    /** The derivative row for a version+kind, when it exists. */
    public function findForVersion(int $assetVersionId, string $kind): ?AssetPreviewDerivative;

    /**
     * The derivative row carrying this EXACT object key (the preview
     * route's resolution surface — the allowlist is structural: only a
     * derived/ object_key minted by the pipeline can ever match, and
     * only a GENERATED row is servable).
     */
    public function findByObjectKey(string $objectKey): ?AssetPreviewDerivative;

    /**
     * READY asset_version ids lacking ANY derivative row for the kind
     * (the generation queue's selection; non-ready versions are never
     * selected — only a promoted master can have a preview).
     *
     * @return list<int>
     */
    public function findVersionIdsNeedingPreview(string $kind, int $limit): array;
}
