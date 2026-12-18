<?php

declare(strict_types=1);

namespace Modules\Search\Domain\ValueObjects;

use Modules\Search\Domain\Exceptions\InvalidSearchFilter;

/**
 * Structured filter set for search & discovery (SRC-002, MUST).
 *
 * Supported dimensions (PRD §6.3 taxonomy + commercial attributes):
 *  - classification: font metadata classification (single-select allowlist)
 *  - category slug   (taxonomy)
 *  - tag slug        (taxonomy)
 *  - style descriptor (font style descriptor, e.g. bold/italic/condensed)
 *  - price range in integer minor units (CONVENTIONS: money as int minor
 *    units; currency is carried per product — see the module report's
 *    currency caveat)
 *
 * All filters are optional; a combination is applied conjunctively (AND)
 * by the projection repository in ONE consistent indexed query (SRC-002
 * acceptance).
 *
 * @covers SRC-002
 */
final class SearchFilters
{
    /**
     * Classification allowlist, verbatim from the PRD §6.3 font metadata
     * attribute list: serif/sans/mono/display/script/handwriting/variable/
     * other. Values outside this list are rejected (CAT-003: filters only
     * show valid values).
     */
    public const ALLOWED_CLASSIFICATIONS = [
        'serif', 'sans', 'mono', 'display', 'script', 'handwriting', 'variable', 'other',
    ];

    private function __construct(
        public readonly ?string $classification,
        public readonly ?string $categorySlug,
        public readonly ?string $tagSlug,
        public readonly ?string $styleDescriptor,
        public readonly ?int $priceMinMinor,
        public readonly ?int $priceMaxMinor,
    ) {
    }

    /**
     * Build from raw (already CI4-validation-passed) query input. Absent or
     * blank values drop out; present values must be well-formed (defense in
     * depth behind the presentation validation rules).
     *
     * @param array<string, mixed> $query
     *
     * @throws InvalidSearchFilter on malformed values
     */
    public static function fromUserInput(array $query): self
    {
        $classification = self::optionalClassification((string) ($query['classification'] ?? ''));
        $categorySlug   = self::optionalSlug((string) ($query['category'] ?? ''));
        $tagSlug        = self::optionalSlug((string) ($query['tag'] ?? ''));
        $style          = self::optionalSlug((string) ($query['style'] ?? ''));
        $priceMin       = self::optionalMinor($query['price_min'] ?? null, 'price_min');
        $priceMax       = self::optionalMinor($query['price_max'] ?? null, 'price_max');

        if ($priceMin !== null && $priceMax !== null && $priceMin > $priceMax) {
            throw InvalidSearchFilter::invalidPriceRange($priceMin, $priceMax);
        }

        return new self($classification, $categorySlug, $tagSlug, $style, $priceMin, $priceMax);
    }

    public function isEmpty(): bool
    {
        return $this->classification === null
            && $this->categorySlug === null
            && $this->tagSlug === null
            && $this->styleDescriptor === null
            && $this->priceMinMinor === null
            && $this->priceMaxMinor === null;
    }

    /**
     * View/analytics-friendly map (applied values only; taxonomy values and
     * integer money only — no PII).
     *
     * @return array<string, string|int>
     */
    public function toArray(): array
    {
        $map = [];

        foreach ($this->asList() as $key => $value) {
            if ($value !== null) {
                $map[$key] = $value;
            }
        }

        return $map;
    }

    /**
     * @return array{classification: ?string, category: ?string, tag: ?string, style: ?string, price_min: ?int, price_max: ?int}
     */
    private function asList(): array
    {
        return [
            'classification' => $this->classification,
            'category'       => $this->categorySlug,
            'tag'            => $this->tagSlug,
            'style'          => $this->styleDescriptor,
            'price_min'      => $this->priceMinMinor,
            'price_max'      => $this->priceMaxMinor,
        ];
    }

    private static function optionalClassification(string $raw): ?string
    {
        $value = trim($raw);

        if ($value === '') {
            return null;
        }

        if (! in_array($value, self::ALLOWED_CLASSIFICATIONS, true)) {
            throw InvalidSearchFilter::unknownClassification($value);
        }

        return $value;
    }

    /** Taxonomy slugs are alpha-dash (CONVENTIONS: unique slug `slug`). */
    private static function optionalSlug(string $raw): ?string
    {
        $value = trim($raw);

        if ($value === '') {
            return null;
        }

        if (preg_match('/^[a-z0-9-]+$/', $value) !== 1 || strlen($value) > 191) {
            throw InvalidSearchFilter::invalidSlug($value);
        }

        return $value;
    }

    /**
     * Price bounds are integer minor units (SRC-002; CONVENTIONS money
     * representation). Non-negative.
     *
     * @param mixed $raw
     */
    private static function optionalMinor(mixed $raw, string $field): ?int
    {
        if ($raw === null || $raw === '') {
            return null;
        }

        if (is_int($raw)) {
            $value = $raw;
        } elseif (is_string($raw) && preg_match('/^\d+$/', $raw) === 1) {
            $value = (int) $raw;
        } else {
            throw InvalidSearchFilter::invalidPriceValue($field);
        }

        if ($value < 0) {
            throw InvalidSearchFilter::invalidPriceValue($field);
        }

        return $value;
    }
}
