<?php

declare(strict_types=1);

namespace Modules\Catalog\Domain\Exceptions;

use Modules\Catalog\Domain\Enums\ProductStatus;
use RuntimeException;

/**
 * Product content edits are only allowed while the product is editable
 * (draft or changes_requested — CAT-001 draft CRUD + rework loop). Editing
 * in any other state is a PRD-silent path that stays closed instead of
 * inventing an edit flow for published products (see CAT-008 NEEDS_REVIEW
 * note on post-publish edits).
 *
 * @covers CAT-001 CAT-008
 */
final class ProductNotEditable extends RuntimeException
{
    public static function inState(ProductStatus $status): self
    {
        return new self(sprintf(
            'Product content can only be edited while draft or changes_requested (current: "%s").',
            $status->value,
        ));
    }
}
