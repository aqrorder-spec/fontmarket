<?php

declare(strict_types=1);

namespace Modules\License\Domain\Entities;

use DateTimeImmutable;
use InvalidArgumentException;
use JsonException;

/**
 * Purchase-time license terms snapshot (LIC-002 tail + LIC-003 basis;
 * invariant 11: later template/fee/price changes never mutate it).
 *
 * The frozen order item's decoded license_snapshot payload is re-persisted
 * VERBATIM as terms (JSON), together with the identity links the item
 * carried (license_option_id / license_template_id) and the effective price
 * basis at purchase. The row is written once (order_item_id UNIQUE in
 * license_snapshots) and only ever read afterwards.
 *
 * Pure PHP (no CI4 dependencies) per ARCHITECTURE.md Domain layering.
 *
 * @covers LIC-003
 */
final class LicenseSnapshot
{
    public const TEMPLATE_VERSION_MAX_LENGTH = 50;

    /**
     * @param array<string, mixed> $terms frozen order-item license_snapshot payload
     *                                   (template name/description/usage limits at purchase)
     */
    private function __construct(
        public readonly ?int $id,
        public readonly int $orderItemId,
        public readonly ?int $licenseOptionId,
        public readonly ?int $licenseTemplateId,
        public readonly array $terms,
        public readonly string $currency,
        public readonly int $priceMinor,
        public readonly ?string $templateVersion,
        public readonly ?DateTimeImmutable $createdAt,
    ) {
        if ($orderItemId <= 0) {
            throw new InvalidArgumentException('License snapshot requires a positive order_item_id.');
        }

        if (preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid ISO-4217 currency "%s".', $currency));
        }

        if ($priceMinor < 0) {
            throw new InvalidArgumentException('Snapshot price must be non-negative integer minor units (ADR-0010).');
        }

        if (
            $templateVersion !== null
            && ($templateVersion === '' || strlen($templateVersion) > self::TEMPLATE_VERSION_MAX_LENGTH)
        ) {
            throw new InvalidArgumentException(
                'template_version must be 1..' . self::TEMPLATE_VERSION_MAX_LENGTH . ' characters when present.',
            );
        }
    }

    /**
     * Build from the frozen OrderWithItems item row (frozen Order seam
     * consumption contract). The decoded license_snapshot payload is stored
     * verbatim; the per-unit effective price basis comes from
     * unit_price_minor; template_version is read from the frozen payload
     * when the checkout snapshot carried one (NEEDS_REVIEW: license_templates
     * part 1 has no version column — see the 0900 migration docblock).
     *
     * @param array<string, mixed> $item frozen order item row (id, license_option_id, license_snapshot, unit_price_minor, ...)
     */
    public static function fromOrderItem(array $item, string $currency): self
    {
        $decoded = $item['license_snapshot'] ?? null;

        $terms = is_array($decoded) ? $decoded : [];

        if ($terms === []) {
            throw new InvalidArgumentException(
                'Order item carries no license_snapshot payload; nothing to persist (LIC-002 basis missing).',
            );
        }

        $templateVersion = isset($terms['template_version']) && is_string($terms['template_version'])
            ? $terms['template_version']
            : null;

        $optionId  = isset($item['license_option_id']) ? (int) $item['license_option_id'] : null;
        $templateId = isset($terms['template_id']) ? (int) $terms['template_id'] : null;

        return new self(
            id: null,
            orderItemId: (int) ($item['id'] ?? 0),
            licenseOptionId: ($optionId !== null && $optionId > 0) ? $optionId : null,
            licenseTemplateId: ($templateId !== null && $templateId > 0) ? $templateId : null,
            terms: $terms,
            currency: $currency,
            priceMinor: max(0, (int) ($item['unit_price_minor'] ?? 0)),
            templateVersion: $templateVersion === '' ? null : $templateVersion,
            createdAt: null,
        );
    }

    /** Row shape for persistence (allowed fields only; timestamps model-managed). */
    public static function fromRow(array $row): self
    {
        $terms = [];

        if (isset($row['terms_snapshot']) && is_string($row['terms_snapshot']) && $row['terms_snapshot'] !== '') {
            try {
                $decoded = json_decode($row['terms_snapshot'], true, 512, JSON_THROW_ON_ERROR);
                $terms = is_array($decoded) ? $decoded : [];
            } catch (JsonException) {
                $terms = [];
            }
        }

        return new self(
            id: isset($row['id']) ? (int) $row['id'] : null,
            orderItemId: (int) ($row['order_item_id'] ?? 0),
            licenseOptionId: isset($row['license_option_id']) ? (int) $row['license_option_id'] : null,
            licenseTemplateId: isset($row['license_template_id']) ? (int) $row['license_template_id'] : null,
            terms: $terms,
            currency: (string) ($row['currency'] ?? ''),
            priceMinor: (int) ($row['price_minor'] ?? 0),
            templateVersion: isset($row['template_version']) ? (string) $row['template_version'] : null,
            createdAt: self::toDateTime($row['created_at'] ?? null),
        );
    }

    /** @return array<string, string|int|null> */
    public function toRow(): array
    {
        return [
            'order_item_id'      => $this->orderItemId,
            'license_option_id'  => $this->licenseOptionId,
            'license_template_id' => $this->licenseTemplateId,
            'terms_snapshot'     => json_encode($this->terms, JSON_THROW_ON_ERROR),
            'currency'           => $this->currency,
            'price_minor'        => $this->priceMinor,
            'template_version'   => $this->templateVersion,
        ];
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id'                  => $this->id,
            'order_item_id'       => $this->orderItemId,
            'license_option_id'  => $this->licenseOptionId,
            'license_template_id' => $this->licenseTemplateId,
            'terms'               => $this->terms,
            'currency'            => $this->currency,
            'price_minor'         => $this->priceMinor,
            'template_version'    => $this->templateVersion,
            'created_at'          => $this->createdAt?->format('Y-m-d H:i:s'),
        ];
    }

    private static function toDateTime(mixed $value): ?DateTimeImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }

        return $value instanceof DateTimeImmutable ? $value : new DateTimeImmutable((string) $value);
    }
}
