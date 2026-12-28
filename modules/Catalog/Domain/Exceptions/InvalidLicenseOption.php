<?php

declare(strict_types=1);

namespace Modules\Catalog\Domain\Exceptions;

use RuntimeException;

/**
 * License option rejected on the product pricing surface (CAT-006): the
 * referenced license template is unknown or deactivated. Template state is
 * resolved through the frozen License module seam
 * (Modules\License\Application\Contracts\LicenseOptionQueryInterface) —
 * Catalog never reads license_templates directly (PRD §8.3).
 *
 * @covers CAT-006
 */
final class InvalidLicenseOption extends RuntimeException
{
    public static function unknownTemplate(int $templateId): self
    {
        return new self(sprintf('License template #%d does not exist.', $templateId));
    }

    public static function inactiveTemplate(int $templateId): self
    {
        return new self(sprintf('License template #%d is deactivated and cannot be configured on products.', $templateId));
    }

    /** PM3-CAT-02: one license template appears twice in the pricing input (the (product, template) pair is UNIQUE). */
    public static function duplicateTemplate(int $templateId): self
    {
        return new self(sprintf('License template #%d is listed more than once.', $templateId));
    }
}
