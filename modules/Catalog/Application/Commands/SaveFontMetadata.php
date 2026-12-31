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
use Modules\Catalog\Domain\Contracts\FontMetadataRepositoryInterface;
use Modules\Catalog\Domain\Contracts\ProductRepositoryInterface;
use Modules\Catalog\Domain\Entities\FontMetadata;
use Modules\Catalog\Domain\Entities\Product;
use Modules\Catalog\Domain\Enums\Classification;
use Modules\Catalog\Domain\Enums\MetadataSource;
use Modules\Catalog\Domain\Exceptions\ProductNotFound;
use Modules\Catalog\Domain\Exceptions\ProductNotEditable;

/**
 * Record the family's glyph/language metadata (CAT-004, SHOULD: metadata
 * from validated creator input with the source recorded — this path always
 * stamps metadata_source = 'creator_input'; 'analysis' rows are written by
 * the future Asset module pipeline and never fabricated here).
 *
 * JSON shape validation (plain validated input, PRD acceptance):
 *   - variableAxes / supportedScripts / supportedLanguages / opentypeFeatures:
 *     JSON list of short strings;
 *   - glyphCoverage: JSON object (map) of string keys.
 * Values arriving as arrays are re-encoded; invalid shapes are rejected.
 *
 * Authorization: CATALOG_PRODUCTS_MANAGE AND product ownership (IDOR);
 * editable gate applies (draft | changes_requested).
 *
 * @covers CAT-004 CAT-008
 */
final class SaveFontMetadata
{
    private const LIST_ITEM_MAX_LENGTH = 64;
    private const COVERAGE_KEY_MAX_LENGTH = 64;

    public function __construct(
        private readonly ProductRepositoryInterface $products,
        private readonly FontMetadataRepositoryInterface $metadata,
        private readonly RecordProductVersion $versions,
        private readonly AuditWriterInterface $audit,
    ) {
    }

    /**
     * @param array{
     *     classification: string,
     *     variableAxes?: array<string>|string|null,
     *     supportedScripts?: array<string>|string|null,
     *     supportedLanguages?: array<string>|string|null,
     *     glyphCoverage?: array<string, mixed>|string|null,
     *     opentypeFeatures?: array<string>|string|null,
     * } $input
     *
     * @throws AuthorizationDeniedException missing permission or not owner
     * @throws ProductNotFound             unknown product id
     * @throws ProductNotEditable           product not editable
     * @throws \InvalidArgumentException   invalid classification or JSON shape
     */
    public function handle(ActorContext $actor, int $productId, array $input): Product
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

        $classification = (string) ($input['classification'] ?? '');

        if (! in_array($classification, Classification::caseValues(), true)) {
            throw new \InvalidArgumentException(sprintf('Unknown classification "%s".', $classification));
        }

        $metadata = FontMetadata::draft(
            fontFamilyId: $product->fontFamilyId,
            classification: $classification,
            variableAxes: $this->encodeList($input['variableAxes'] ?? null, 'variable axes'),
            supportedScripts: $this->encodeList($input['supportedScripts'] ?? null, 'supported scripts'),
            supportedLanguages: $this->encodeList($input['supportedLanguages'] ?? null, 'supported languages'),
            glyphCoverage: $this->encodeMap($input['glyphCoverage'] ?? null, 'glyph coverage'),
            opentypeFeatures: $this->encodeList($input['opentypeFeatures'] ?? null, 'OpenType features'),
            source: MetadataSource::CREATOR_INPUT,
        );

        // PM-RIDER-02 (PM3-CAT-08): the effects run inside the
        // AtomicTransaction kernel — a silently failed statement can never
        // commit through the bare primitive.
        $final = AtomicTransaction::run(
            'font_metadata#' . $productId,
            function () use ($metadata, $product, $productId, $classification, $actor) {
            $this->metadata->upsert($metadata);

            $final = $this->versions->recordChange(
                $product,
                'font metadata updated',
                null,
                $actor->userId,
            );

            $this->audit->record(
                'catalog.font_metadata_saved',
                'product',
                $productId,
                [
                    'creator_id'     => $product->creatorId,
                    'classification'  => $classification,
                    'metadata_source' => MetadataSource::CREATOR_INPUT->value,
                    'version'         => $final->version,
                    'correlation_id'  => $actor->correlationId,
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

    /**
     * Normalize a list-shaped field: array in → validated + re-encoded;
     * string in → must already BE a JSON list; null → null.
     */
    private function encodeList(array|string|null $value, string $label): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_string($value)) {
            $decoded = json_decode($value, true);

            if (! is_array($decoded)) {
                throw new \InvalidArgumentException(sprintf('%s must be a JSON list of strings.', ucfirst($label)));
            }

            $value = $decoded;
        }

        foreach ($value as $item) {
            if (! is_string($item) || $item === '' || strlen($item) > self::LIST_ITEM_MAX_LENGTH) {
                throw new \InvalidArgumentException(sprintf(
                    '%s items must be non-empty strings of at most %d characters.',
                    ucfirst($label),
                    self::LIST_ITEM_MAX_LENGTH,
                ));
            }
        }

        return (string) json_encode(array_values($value), JSON_UNESCAPED_SLASHES);
    }

    /**
     * Normalize a map-shaped field (glyph coverage): array in → validated +
     * re-encoded; string in → must already be a JSON object; null → null.
     *
     * @param array<string, mixed>|string|null $value
     */
    private function encodeMap(array|string|null $value, string $label): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_string($value)) {
            $decoded = json_decode($value, true);

            if (! is_array($decoded)) {
                throw new \InvalidArgumentException(sprintf('%s must be a JSON object.', ucfirst($label)));
            }

            $value = $decoded;
        }

        foreach (array_keys($value) as $key) {
            if (! is_string($key) || $key === '' || strlen($key) > self::COVERAGE_KEY_MAX_LENGTH) {
                throw new \InvalidArgumentException(sprintf(
                    '%s keys must be non-empty strings of at most %d characters.',
                    ucfirst($label),
                    self::COVERAGE_KEY_MAX_LENGTH,
                ));
            }
        }

        return (string) json_encode($value, JSON_UNESCAPED_SLASHES);
    }
}
