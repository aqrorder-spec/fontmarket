<?php

declare(strict_types=1);

namespace Modules\Catalog\Application\Commands;

use Common\Authorization\ActorContext;
use Common\Authorization\AuthorizationDeniedException;
use Common\Authorization\Authorizer;
use Common\Authorization\Permissions;
use Common\Contracts\AuditWriterInterface;
use Common\Tx\AtomicTransaction;
use Modules\Catalog\Domain\Contracts\FontFamilyRepositoryInterface;
use Modules\Catalog\Domain\Contracts\ProductRepositoryInterface;
use Modules\Catalog\Domain\Entities\FontFamily;
use Modules\Catalog\Domain\Entities\Product;
use Modules\Catalog\Domain\Exceptions\ProductSlugTaken;

/**
 * Create a draft font family product (CAT-001: creator can create, edit,
 * and save drafts; drafts never appear in the public catalog).
 *
 * The product is the commercial wrapper of a font family: this command
 * creates the font_families row (family name, foundry) and the products
 * row (slug, display name, descriptions, status=draft, version=1) in ONE
 * transaction, and appends the version-1 snapshot row to product_versions
 * (CAT-008 trace starts at creation).
 *
 * Authorization: CATALOG_PRODUCTS_MANAGE + implicit ownership (the product
 * is created by the actor for the actor). Guests are denied.
 *
 * Phase-6 invalidation strategy (PRD §15.2): NONE — the created
 * product is a DRAFT, invisible to every public seam, so no cache
 * namespace is bumped.
 *
 * @covers CAT-001 CAT-008
 */
final class CreateProduct
{
    public function __construct(
        private readonly ProductRepositoryInterface $products,
        private readonly FontFamilyRepositoryInterface $families,
        private readonly RecordProductVersion $versions,
        private readonly AuditWriterInterface $audit,
    ) {
    }

    /**
     * @param array{
     *     slug: string,
     *     displayName: string,
     *     familyName: string,
     *     foundry?: string|null,
     *     shortDescription?: string|null,
     *     fullDescription?: string|null,
     *     designStory?: string|null,
     *     usageNotes?: string|null,
     * } $input
     *
     * @throws AuthorizationDeniedException guest actor or missing permission
     * @throws \InvalidArgumentException    invalid identity/description fields
     * @throws ProductSlugTaken             slug already used
     *
     * @return int created product id
     */
    public function handle(ActorContext $actor, array $input): int
    {
        $userId = $actor->userId;

        if ($userId === null) {
            throw AuthorizationDeniedException::forResource(null);
        }

        $authorizer = Authorizer::forActor($actor);
        $authorizer->requirePermission(Permissions::CATALOG_PRODUCTS_MANAGE);

        // Domain objects validate their own invariants (slug format, names).
        $family = FontFamily::draft(
            familyName: (string) ($input['familyName'] ?? ''),
            foundry: $this->nullable($input['foundry'] ?? null),
        );

        if ($this->products->slugExists((string) ($input['slug'] ?? ''))) {
            throw ProductSlugTaken::forSlug((string) ($input['slug'] ?? ''));
        }

        $product = Product::draft(
            creatorId: $userId,
            fontFamilyId: 0, // bound after the family insert below
            slug: (string) ($input['slug'] ?? ''),
            displayName: (string) ($input['displayName'] ?? ''),
            shortDescription: $this->nullable($input['shortDescription'] ?? null),
            fullDescription: $this->nullable($input['fullDescription'] ?? null),
            designStory: $this->nullable($input['designStory'] ?? null),
            usageNotes: $this->nullable($input['usageNotes'] ?? null),
        );

        // PM-RIDER-02 (PM3-CAT-08): the effects run inside the
        // AtomicTransaction kernel — a silently failed statement can never
        // commit through the bare primitive.
        $productId = AtomicTransaction::run(
            'products#' . $product->slugValue(),
            function () use ($family, $product, $userId, $actor) {
            $familyId = $this->families->insert($family);

            $bound = Product::fromRow([
                'creator_id'        => $product->creatorId,
                'font_family_id'    => $familyId,
                'slug'              => $product->slugValue(),
                'display_name'      => $product->displayName,
                'short_description' => $product->shortDescription,
                'full_description'  => $product->fullDescription,
                'design_story'      => $product->designStory,
                'usage_notes'       => $product->usageNotes,
                'price_amount_minor' => null,
                'currency'          => null,
                'status'            => $product->statusValue(),
                'version'           => $product->version,
            ]);

            $productId = $this->products->insert($bound);

            $stored = $this->products->findById($productId) ?? $bound;

            $this->versions->recordInitial(
                $stored,
                'product created (draft)',
                $userId,
            );

            $this->audit->record(
                'catalog.product_created',
                'product',
                $productId,
                [
                    'creator_id'    => $userId,
                    'slug'          => $bound->slugValue(),
                    'correlation_id' => $actor->correlationId,
                ],
            );


            return $productId;
            },
        );


        return $productId;
    }

    private function nullable(mixed $value): ?string
    {
        return $value === null || $value === '' ? null : (string) $value;
    }
}
