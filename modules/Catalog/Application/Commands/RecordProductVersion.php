<?php

declare(strict_types=1);

namespace Modules\Catalog\Application\Commands;

use Common\Time\Clock;
use Modules\Catalog\Domain\Contracts\FontFamilyRepositoryInterface;
use Modules\Catalog\Domain\Contracts\FontMetadataRepositoryInterface;
use Modules\Catalog\Domain\Contracts\FontStyleRepositoryInterface;
use Modules\Catalog\Domain\Contracts\ProductLicenseOptionRepositoryInterface;
use Modules\Catalog\Domain\Contracts\ProductRepositoryInterface;
use Modules\Catalog\Domain\Contracts\ProductVersionRepositoryInterface;
use Modules\Catalog\Domain\Contracts\TaxonomyRepositoryInterface;
use Modules\Catalog\Domain\Entities\Product;
use Modules\Catalog\Domain\Entities\ProductVersion;
use Modules\Catalog\Domain\Exceptions\InvalidProductState;

/**
 * Version-trace recorder shared by every Catalog write command (CAT-008:
 * every persisted product change produces a new aggregate version + a
 * traceable snapshot row in product_versions).
 *
 * NOT a standalone use case (no authorization): it runs INSIDE the calling
 * command's open database transaction — the commands own the actor/state/
 * reason validation, this service owns the version + snapshot discipline:
 *   - recordInitial(): snapshot row for the product's CURRENT version
 *     (creation, version 1).
 *   - recordChange(): bump the aggregate version, persist the product row,
 *     and append the snapshot row for the new version.
 *
 * Phase-6 invalidation strategy (PRD §15.2): NONE — version history
 * feeds no cached projection (the detail page carries the current
 * projection only; publish/archive bump the namespaces that matter).
 *
 * @covers CAT-008
 */
final class RecordProductVersion
{
    public function __construct(
        private readonly ProductRepositoryInterface $products,
        private readonly FontFamilyRepositoryInterface $families,
        private readonly FontStyleRepositoryInterface $styles,
        private readonly FontMetadataRepositoryInterface $metadata,
        private readonly TaxonomyRepositoryInterface $taxonomy,
        private readonly ProductLicenseOptionRepositoryInterface $options,
        private readonly ProductVersionRepositoryInterface $versions,
        private readonly Clock $clock,
    ) {
    }

    /**
     * Append the snapshot row for the product's current version (creation
     * path — CreateProduct inserts the product at version 1 and then calls
     * this). MUST run inside the caller's transaction.
     */
    public function recordInitial(Product $product, string $summary, ?int $changedBy): void
    {
        $this->versions->record(ProductVersion::record(
            (int) ($product->id ?? 0),
            $product->version,
            $product->statusValue(),
            $this->snapshotJson($product),
            $summary,
            null,
            $changedBy,
        ));
    }

    /**
     * Persist the modified product with a bumped aggregate version and
     * append its snapshot row (MUST run inside the caller's transaction).
     * Returns the persisted product (id + new version set).
     */
    public function recordChange(
        Product $updated,
        string $summary,
        ?string $reason = null,
        ?int $changedBy = null,
    ): Product {
        $next = $updated->withNextVersion();

        // PM3-CAT-01: the READ version is the lock token — a false verdict is
        // the typed refusal inside the caller's boundary (its catch-all rolls
        // back; the controllers already map InvalidProductState).
        if (! $this->products->update($next, $updated->version)) {
            throw InvalidProductState::concurrentlyModified((int) ($updated->id ?? 0), $updated->version);
        }

        $this->versions->record(ProductVersion::record(
            (int) ($next->id ?? 0),
            $next->version,
            $next->statusValue(),
            $this->snapshotJson($next),
            $summary,
            $reason,
            $changedBy,
        ));

        return $next;
    }

    /** Full aggregate snapshot document as JSON (explicit assembled state). */
    private function snapshotJson(Product $product): string
    {
        $familyId  = $product->fontFamilyId;
        $productId = (int) ($product->id ?? 0);

        $snapshot = ProductSnapshotAssembler::assemble(
            $product,
            $this->families->findById($familyId),
            $this->styles->listByFamily($familyId),
            $this->metadata->findByFamily($familyId),
            $this->taxonomy->categoriesForProduct($productId),
            $this->taxonomy->tagsForProduct($productId),
            $this->options->listByProduct($productId),
        );

        return (string) json_encode($snapshot, JSON_UNESCAPED_SLASHES);
    }
}
