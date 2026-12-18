<?php

declare(strict_types=1);

namespace Modules\Catalog\Domain\Contracts;

use Modules\Catalog\Domain\Entities\FontFamily;

/**
 * Font family persistence contract (CAT-001: created in the same use-case
 * transaction as its product; CAT-002/CAT-004 anchor table).
 *
 * Implementations: Modules\Catalog\Infrastructure\Repositories\FontFamilyRepository.
 */
interface FontFamilyRepositoryInterface
{
    /** Insert a new family row; returns the new id. */
    public function insert(FontFamily $family): int;

    /** Persist an identity update (family_name/foundry). */
    public function update(FontFamily $family): void;

    /** Find one family by primary key. */
    public function findById(int $id): ?FontFamily;

    /** The family bound to a product (1:1, products.font_family_id). */
    public function findByProductId(int $productId): ?FontFamily;
}
