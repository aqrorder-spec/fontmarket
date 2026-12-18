<?php

declare(strict_types=1);

namespace Modules\Catalog\Application\Queries;

use Modules\Catalog\Application\Contracts\ProductPricingQueryInterface;
use Modules\Catalog\Application\DTO\ProductLicenseOptionSummary;
use Modules\Catalog\Domain\Contracts\ProductLicenseOptionRepositoryInterface;
use Modules\Catalog\Domain\Contracts\ProductRepositoryInterface;
use Modules\Catalog\Domain\Entities\ProductLicenseOption;
use Modules\License\Config\Services as LicenseServices;

/**
 * Read side over per-product license options + price configuration
 * (CAT-006). Implements the frozen cross-module ProductPricingQueryInterface
 * seam (Cart/Checkout/Order consume it later for CHK-001 validation and
 * checkout-time snapshot building — server-side truth only, FRONTEND-DATA-01).
 *
 * Read-only; no authorization gate (module-internal + cross-module read
 * contract per PRD §8.3 — callers own their authorization semantics).
 *
 * @covers CAT-006
 */
final class ProductPricingQuery implements ProductPricingQueryInterface
{
    public function __construct(
        private readonly ProductLicenseOptionRepositoryInterface $options,
        private readonly ProductRepositoryInterface $products,
    ) {
    }

    public function activeOptionsForProduct(int $productId): array
    {
        $product = $this->products->findById($productId);

        return array_map(
            fn (ProductLicenseOption $option): ProductLicenseOptionSummary
                => ProductLicenseOptionSummary::fromRow(
                    $this->withResolvedTemplateName($option->toArray() + [
                        'product_currency' => $product?->currency,
                    ]),
                ),
            $this->options->listByProduct($productId, true),
        );
    }

    public function findActiveOption(int $productId, int $optionId): ?ProductLicenseOptionSummary
    {
        $option = $this->options->findByIdForProduct($productId, $optionId);

        if ($option === null || ! $option->isActive) {
            return null;
        }

        $product = $this->products->findById($productId);

        return ProductLicenseOptionSummary::fromRow(
            $this->withResolvedTemplateName(
                $option->toArray() + ['product_currency' => $product?->currency],
            ),
        );
    }

    /**
     * RECONCILED 2026-12-18: template name via License seam (Cart 7-a flag).
     *
     * The option row carries only `license_template_id`; the summary's
     * templateName was previously always NULL (no join to license_templates
     * inside Catalog — deliberate boundary). Resolve the display name
     * through the frozen License read seam
     * (LicenseOptionQueryInterface::find -> LicenseTemplateSummary::name).
     * A missing template (deactivated/deleted) stays NULL — this is a
     * current-configuration read, never a hard failure.
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function withResolvedTemplateName(array $row): array
    {
        $templateId = (int) ($row['license_template_id'] ?? 0);

        if ($templateId > 0) {
            $template = LicenseServices::licenseOptionQuery()->find($templateId);

            $row['template_name'] = $template?->name;
        }

        return $row;
    }
}
