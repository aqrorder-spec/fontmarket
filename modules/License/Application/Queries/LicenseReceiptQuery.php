<?php

declare(strict_types=1);

namespace Modules\License\Application\Queries;

use Modules\License\Application\Contracts\LicenseReceiptQueryInterface;
use Modules\License\Infrastructure\Models\EntitlementsModel;

/**
 * License receipt read side (LIC-006, SHOULD).
 *
 * One buyer-scoped JOIN projection over committed facts: the entitlement,
 * its order (number/status/totals basis), the frozen order item, and the
 * purchase-time license snapshot (name, description, usage limits,
 * template_version) — plus the deterministic verification hash binding
 * them together (see LicenseReceiptQueryInterface for the SHOULD-grade
 * claim: deterministic digest over STORED columns, no PKI claims).
 *
 * Receipts are READ-ONLY views: nothing is persisted at receipt time and
 * the query performs no writes (PRD §27.3 render path stays side-effect
 * free).
 *
 * RECONCILED against the Order module's 0700 migration (same-wave sibling,
 * now on disk): the orders total columns (subtotal/discount/fee/tax/total
 * minor) match the real schema exactly.
 *
 * @covers LIC-006
 */
final class LicenseReceiptQuery implements LicenseReceiptQueryInterface
{
    /**
     * Full receipt projection (explicit columns; never SELECT *).
     *
     * The hash inputs are order_number, entitlement id, template_version,
     * price_minor — all STORED columns, so the digest is reproducible.
     */
    private const RECEIPT_PROJECTION = 'entitlements.id, entitlements.order_id, entitlements.product_id, '
        . 'entitlements.asset_version_id, entitlements.status, entitlements.status_reason, '
        . 'entitlements.created_at AS granted_at, '
        . 'order_items.product_display_name, order_items.product_slug, '
        . 'order_items.quantity, order_items.unit_price_minor, order_items.discount_minor, '
        . 'order_items.total_minor AS item_total_minor, '
        . 'license_snapshots.terms_snapshot, license_snapshots.template_version, '
        . 'license_snapshots.currency, license_snapshots.price_minor, '
        . 'orders.order_number, orders.status AS order_status, orders.currency AS order_currency, '
        . 'orders.subtotal_minor, orders.discount_minor, orders.fee_minor, orders.tax_minor, '
        . 'orders.total_minor, orders.paid_at, orders.placed_at';

    public function __construct(private readonly EntitlementsModel $model)
    {
    }

    /**
     * @return array<string, mixed>|null
     */
    public function receiptFor(int $buyerId, int $entitlementId): ?array
    {
        $row = $this->model->builder()
            ->select(self::RECEIPT_PROJECTION)
            ->where('entitlements.buyer_id', $buyerId)
            ->where('entitlements.id', $entitlementId)
            ->join('order_items', 'order_items.id = entitlements.order_item_id')
            ->join('license_snapshots', 'license_snapshots.id = entitlements.license_snapshot_id')
            ->join('orders', 'orders.id = entitlements.order_id')
            ->limit(1)
            ->get()
            ->getRowArray();

        if ($row === null) {
            return null;
        }

        $templateVersion = isset($row['template_version']) && $row['template_version'] !== null
            ? (string) $row['template_version']
            : null;

        $verificationHash = hash(
            'sha256',
            implode('|', [
                (string) ($row['order_number'] ?? ''),
                (string) ($row['id'] ?? 0),
                $templateVersion ?? '',
                (string) (int) ($row['price_minor'] ?? 0),
            ]),
        );

        $terms = [];

        if (isset($row['terms_snapshot']) && is_string($row['terms_snapshot']) && $row['terms_snapshot'] !== '') {
            $decoded = json_decode($row['terms_snapshot'], true);
            $terms = is_array($decoded) ? $decoded : [];
        }

        return [
            'entitlement' => [
                'id'                => (int) ($row['id'] ?? 0),
                'order_id'          => (int) ($row['order_id'] ?? 0),
                'product_id'        => (int) ($row['product_id'] ?? 0),
                'asset_version_id'  => isset($row['asset_version_id']) ? (int) $row['asset_version_id'] : null,
                'status'            => (string) ($row['status'] ?? ''),
                'status_reason'     => $row['status_reason'] ?? null,
                'granted_at'        => $row['granted_at'] ?? null,
            ],
            'order' => [
                'order_number'    => (string) ($row['order_number'] ?? ''),
                'status'          => (string) ($row['order_status'] ?? ''),
                'currency'        => (string) ($row['order_currency'] ?? ''),
                'subtotal_minor'  => (int) ($row['subtotal_minor'] ?? 0),
                'discount_minor'  => (int) ($row['discount_minor'] ?? 0),
                'fee_minor'       => (int) ($row['fee_minor'] ?? 0),
                'tax_minor'       => (int) ($row['tax_minor'] ?? 0),
                'total_minor'     => (int) ($row['total_minor'] ?? 0),
                'placed_at'       => $row['placed_at'] ?? null,
                'paid_at'         => $row['paid_at'] ?? null,
            ],
            'item' => [
                'product_display_name' => (string) ($row['product_display_name'] ?? ''),
                'product_slug'         => (string) ($row['product_slug'] ?? ''),
                'quantity'             => (int) ($row['quantity'] ?? 1),
                'unit_price_minor'     => (int) ($row['unit_price_minor'] ?? 0),
                'discount_minor'       => (int) ($row['discount_minor'] ?? 0),
                'item_total_minor'    => (int) ($row['item_total_minor'] ?? 0),
            ],
            'license' => [
                'terms'           => $terms,
                'template_version' => $templateVersion,
                'currency'        => (string) ($row['currency'] ?? ''),
                'price_minor'     => (int) ($row['price_minor'] ?? 0),
            ],
            'verification_hash' => $verificationHash,
        ];
    }
}
