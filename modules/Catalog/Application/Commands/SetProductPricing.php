<?php

declare(strict_types=1);

namespace Modules\Catalog\Application\Commands;

use Common\Authorization\ActorContext;
use Common\Authorization\AuthorizationDeniedException;
use Common\Authorization\Authorizer;
use Common\Authorization\Permissions;
use Common\Cache\CacheAside;
use Common\Tx\AtomicTransaction;
use Common\Cache\CacheNamespaces;
use Common\Contracts\AuditWriterInterface;
use Common\Money\Money;
use Modules\Catalog\Domain\Contracts\ProductLicenseOptionRepositoryInterface;
use Modules\Catalog\Domain\Contracts\ProductRepositoryInterface;
use Modules\Catalog\Domain\Entities\Product;
use Modules\Catalog\Domain\Entities\ProductLicenseOption;
use Modules\Catalog\Domain\Exceptions\InvalidLicenseOption;
use Modules\Catalog\Domain\Exceptions\ProductNotFound;
use Modules\Catalog\Domain\Exceptions\ProductNotEditable;
use Modules\License\Application\Contracts\LicenseOptionQueryInterface;

/**
 * Configure a product's price and license options (CAT-006: creator dapat
 * mengatur lisensi dan harga).
 *
 *   - Price: integer minor units + ISO currency (Money VO validation,
 *     ADR-0010); unsetting (null/null) is allowed at this stage.
 *   - License options: list of {templateId, priceOverrideMinor, isDefault,
 *     isActive} rows persisted into product_license_options (License part
 *     2 table owned by Catalog). Every templateId is validated through the
 *     FROZEN License module seam (LicenseOptionQueryInterface::find) —
 *     unknown or deactivated templates are rejected; Catalog never reads
 *     license_templates directly (PRD §8.3).
 *   - Checkout-time snapshot discipline (PRD CAT-006 acceptance) is the
 *     Cart/Checkout/Order modules' concern — this command persists the
 *     current configuration only.
 *
 * Authorization: CATALOG_PRODUCTS_MANAGE AND product ownership (IDOR);
 * editable gate applies (draft | changes_requested).
 *
 * @covers CAT-006 CAT-008
 */
final class SetProductPricing
{
    public function __construct(
        private readonly ProductRepositoryInterface $products,
        private readonly ProductLicenseOptionRepositoryInterface $options,
        private readonly LicenseOptionQueryInterface $licenseTemplates,
        private readonly RecordProductVersion $versions,
        private readonly AuditWriterInterface $audit,
    ) {
    }

    /**
     * @param array{priceMinor?: int|null, currency?: string|null} $price
     * @param list<array{templateId: int, priceOverrideMinor?: int|null, isDefault?: bool, isActive?: bool}> $options
     *
     * @throws AuthorizationDeniedException missing permission or not owner
     * @throws ProductNotFound             unknown product id
     * @throws ProductNotEditable           product not editable
     * @throws InvalidLicenseOption         unknown/deactivated license template
     * @throws \InvalidArgumentException  invalid money values
     */
    public function handle(ActorContext $actor, int $productId, array $price, array $options): Product
    {
        $authorizer = Authorizer::forActor($actor);
        $authorizer->requirePermission(Permissions::CATALOG_PRODUCTS_MANAGE);

        $product = $this->products->findById($productId);

        if ($product === null) {
            throw ProductNotFound::forId($productId);
        }

        $authorizer->requireOwnership($product->creatorId);

        if (! $product->isEditable()) {
            throw ProductNotEditable::inState($product->status);
        }

        $priceMinor = $price['priceMinor'] ?? null;
        $currency   = $price['currency'] ?? null;

        // Money VO validates the pair (non-negative minor units, ISO-4217).
        if ($priceMinor !== null || $currency !== null) {
            Money::fromMinor((int) $priceMinor, (string) $currency);
        }

        $rows  = [];
        $seen  = [];

        foreach ($options as $option) {
            $templateId = (int) ($option['templateId'] ?? 0);

            // PM3-CAT-02: one template twice in the input would reach the
            // (product, template) UNIQUE floor as a raw death — the typed
            // input-floor refusal comes first.
            if (isset($seen[$templateId])) {
                throw InvalidLicenseOption::duplicateTemplate($templateId);
            }

            $seen[$templateId] = true;

            // Frozen License seam: template must exist AND be active.
            $template = $this->licenseTemplates->find($templateId);

            if ($template === null) {
                throw InvalidLicenseOption::unknownTemplate($templateId);
            }

            if (! $template->isActive) {
                throw InvalidLicenseOption::inactiveTemplate($templateId);
            }

            $override = $option['priceOverrideMinor'] ?? null;

            if ($override !== null && (int) $override < 0) {
                throw new \InvalidArgumentException('Price override minor units must be non-negative.');
            }

            $rows[] = ProductLicenseOption::draft(
                productId: $productId,
                licenseTemplateId: $templateId,
                priceOverrideMinor: $override === null ? null : (int) $override,
                isDefault: (bool) ($option['isDefault'] ?? false),
                isActive: (bool) ($option['isActive'] ?? true),
            );
        }

        $priced = $product->withPricing(
            priceMinor: $priceMinor === null ? null : (int) $priceMinor,
            currency: $currency === null ? null : (string) $currency,
        );

        // PM-RIDER-02 (PM3-CAT-08): the effects run inside the
        // AtomicTransaction kernel — a silently failed statement can never
        // commit through the bare primitive.
        $final = AtomicTransaction::run(
            'product_license_options#' . $productId,
            function () use ($productId, $rows, $priced, $actor, $priceMinor, $currency, $product) {
            $this->options->replaceForProduct($productId, $rows);

            $final = $this->versions->recordChange(
                $priced,
                'pricing and license options updated',
                null,
                $actor->userId,
            );

            $this->audit->record(
                'catalog.product_pricing_saved',
                'product',
                $productId,
                [
                    'creator_id'     => $product->creatorId,
                    'price_set'      => $priceMinor !== null,
                    'currency'       => $currency,
                    'options'        => count($rows),
                    'version'        => $final->version,
                    'correlation_id' => $actor->correlationId,
                ],
            );


            return $final;
            },
        );

            // Phase-6 cache-aside: bump the namespace version(s) (PRD §15.2)
            // AFTER commit — a rollback must never drop a live entry.
            CacheAside::invalidate(CacheNamespaces::CATALOG_PRODUCTS);


        return $final;
    }
}
