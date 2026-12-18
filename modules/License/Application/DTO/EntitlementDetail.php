<?php

declare(strict_types=1);

namespace Modules\License\Application\DTO;

/**
 * Purchase-library detail row (LIC-004 + LIC-006 basis): summary facts plus
 * the license-terms specifics (usage limits, template version, price basis)
 * and the deterministic receipt verification hash.
 *
 * The hash is recomputed from STORED columns only
 * (order_number|entitlement_id|template_version|price_minor), so a receipt
 * rendered today verifies against the order + the purchased terms version
 * for as long as those rows exist (LIC-006 SHOULD-grade: deterministic
 * digest, no PKI claim — see LicenseReceiptQueryInterface).
 *
 * @covers LIC-004 LIC-006
 */
final class EntitlementDetail
{
    /**
     * @param array<string, mixed> $terms decoded license_snapshots.terms_snapshot
     */
    public function __construct(
        public readonly int $id,
        public readonly int $orderId,
        public readonly int $productId,
        public readonly string $productDisplayName,
        public readonly string $productSlug,
        public readonly string $status,
        public readonly ?string $statusReason,
        public readonly string $orderNumber,
        public readonly ?int $assetVersionId,
        public readonly ?string $grantedAt,
        public readonly ?string $paidAt,
        public readonly string $currency,
        public readonly int $priceMinor,
        public readonly ?string $templateVersion,
        public readonly array $terms,
        public readonly string $receiptHash,
    ) {
    }

    /**
     * @param array<string, mixed> $row joined projection row
     */
    public static function fromRow(array $row): self
    {
        $terms = [];

        if (isset($row['terms_snapshot']) && is_string($row['terms_snapshot']) && $row['terms_snapshot'] !== '') {
            $decoded = json_decode($row['terms_snapshot'], true);
            $terms = is_array($decoded) ? $decoded : [];
        }

        $templateVersion = isset($row['template_version']) && $row['template_version'] !== null
            ? (string) $row['template_version']
            : null;

        $hash = hash(
            'sha256',
            implode('|', [
                (string) ($row['order_number'] ?? ''),
                (string) ($row['id'] ?? 0),
                $templateVersion ?? '',
                (string) (int) ($row['price_minor'] ?? 0),
            ]),
        );

        return new self(
            id: (int) ($row['id'] ?? 0),
            orderId: (int) ($row['order_id'] ?? 0),
            productId: (int) ($row['product_id'] ?? 0),
            productDisplayName: (string) ($row['product_display_name'] ?? ''),
            productSlug: (string) ($row['product_slug'] ?? ''),
            status: (string) ($row['status'] ?? ''),
            statusReason: isset($row['status_reason']) && $row['status_reason'] !== null
                ? (string) $row['status_reason']
                : null,
            orderNumber: (string) ($row['order_number'] ?? ''),
            assetVersionId: isset($row['asset_version_id']) ? (int) $row['asset_version_id'] : null,
            grantedAt: isset($row['granted_at']) ? (string) $row['granted_at'] : null,
            paidAt: isset($row['paid_at']) ? (string) $row['paid_at'] : null,
            currency: (string) ($row['currency'] ?? ''),
            priceMinor: (int) ($row['price_minor'] ?? 0),
            templateVersion: $templateVersion,
            terms: $terms,
            receiptHash: $hash,
        );
    }

    /** @return array<string, mixed> ViewModel contract for views */
    public function toArray(): array
    {
        return [
            'id'                  => $this->id,
            'order_id'            => $this->orderId,
            'product_id'          => $this->productId,
            'product_display_name' => $this->productDisplayName,
            'product_slug'        => $this->productSlug,
            'status'              => $this->status,
            'status_reason'       => $this->statusReason,
            'order_number'        => $this->orderNumber,
            'asset_version_id'    => $this->assetVersionId,
            'granted_at'          => $this->grantedAt,
            'paid_at'             => $this->paidAt,
            'currency'            => $this->currency,
            'price_minor'         => $this->priceMinor,
            'template_version'    => $this->templateVersion,
            'terms'               => $this->terms,
            'receipt_hash'        => $this->receiptHash,
        ];
    }
}
