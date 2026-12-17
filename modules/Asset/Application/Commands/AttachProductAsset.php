<?php

declare(strict_types=1);

namespace Modules\Asset\Application\Commands;

use Common\Authorization\ActorContext;
use Common\Authorization\Authorizer;
use Common\Authorization\AuthorizationDeniedException;
use Common\Authorization\Permissions;
use Common\Contracts\AuditWriterInterface;
use Modules\Asset\Domain\Contracts\AssetRepositoryInterface;
use Modules\Asset\Domain\Contracts\AssetVersionRepositoryInterface;
use Modules\Asset\Domain\Contracts\ProductAssetRepositoryInterface;
use Modules\Asset\Domain\Entities\ProductAsset;
use Modules\Asset\Domain\Exceptions\AssetNotFound;

/**
 * Attach a READY asset version to a product (product_assets link; PRD §10.2;
 * STR-004/STR-007).
 *
 * Guards:
 *   - ASSETS_UPLOAD permission (creator surface);
 *   - ownership of the ASSET (IDOR anchor — version resolved through the
 *     owner-scoped read);
 *   - the pinned version must be `ready` (STR-004 acceptance: invalid files
 *     "can never be published"; STR-006: not-ready assets are unusable).
 *
 * The link pins the EXACT version id: when the creator later uploads a new
 * version, previously attached/published references keep pointing at the
 * version they were built with (STR-007 immutable versioning).
 *
 * NEEDS_REVIEW (cross-module boundary, PRD §8.3): ownership of the PRODUCT
 * is verified by the Catalog module when IT exposes attach flows; this
 * command trusts the caller-supplied product_id shape only. Product-side
 * IDOR verification lands with Catalog (module comms contract).
 *
 * @covers STR-004 STR-007
 */
final class AttachProductAsset
{
    public function __construct(
        private readonly AssetRepositoryInterface $assets,
        private readonly AssetVersionRepositoryInterface $versions,
        private readonly ProductAssetRepositoryInterface $links,
        private readonly AuditWriterInterface $audit,
    ) {
    }

    /**
     * @throws AuthorizationDeniedException actor lacks assets.upload / IDOR
     * @throws AssetNotFound                asset/version not found for actor
     * @throws \InvalidArgumentException    version not ready / duplicate link
     *
     * @return ProductAsset stored link row
     */
    public function handle(ActorContext $actor, int $assetId, int $assetVersionId, int $productId, string $role): ProductAsset
    {
        Authorizer::forActor($actor)->requirePermission(Permissions::ASSETS_UPLOAD);

        $asset = $this->assets->findByIdForOwner($assetId, (int) $actor->userId)
            ?? throw AssetNotFound::forAsset($assetId);

        $version = $this->versions->findByIdForOwner($assetVersionId, (int) $actor->userId)
            ?? throw AssetNotFound::forVersion($assetVersionId);

        if ((int) $version->assetId !== (int) $asset->id) {
            throw new \InvalidArgumentException('The version does not belong to the given asset.');
        }

        // STR-004/STR-006: only a ready version may be attached anywhere.
        if (! $version->isReady()) {
            throw new \InvalidArgumentException(
                sprintf('Version #%d is "%s" — only ready versions can be attached to products.', $version->id ?? 0, $version->status->value),
            );
        }

        if ($this->links->exists($productId, (int) $asset->id, $role)) {
            throw new \InvalidArgumentException('This product/asset/role link already exists.');
        }

        $link = $this->links->insert(ProductAsset::link(
            productId: $productId,
            assetId: (int) $asset->id,
            assetVersionId: (int) $version->id,
            role: $role,
        ));

        $this->audit->record(
            'asset.product_attached',
            'product_asset',
            $link->id,
            [
                'product_id'       => $productId,
                'asset_id'         => $asset->id,
                'asset_version_id' => $version->id,
                'role'             => $role,
                'user_id'          => $actor->userId,
                'correlation_id'   => $actor->correlationId,
            ],
        );

        return $link;
    }
}
