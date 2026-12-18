<?php

declare(strict_types=1);

namespace Tests\Support\License;

use Modules\Order\Application\Contracts\OrderSnapshotQueryInterface;
use Modules\Order\Application\DTO\OrderWithItems;

/**
 * Test double for the FROZEN Order module read seam (OrderSnapshotQueryInterface,
 * PRD §8.3 read contract): canned paid-order snapshots so License issuance
 * tests never depend on the Order module's own repositories (which land in
 * the same wave).
 */
final class FakeOrderSnapshotQuery implements OrderSnapshotQueryInterface
{
    /** @var array<int, OrderWithItems> orderId => snapshot */
    private array $byOrderId = [];

    /** @var array<string, OrderWithItems> orderNumber => snapshot */
    private array $byOrderNumber = [];

    /**
     * @param list<array<string, mixed>> $items frozen item rows (id, product_id,
     *                                         product_slug, product_display_name,
     *                                         license_option_id, license_snapshot
     *                                         decoded array, asset_version_id,
     *                                         unit_price_minor, quantity, ...)
     */
    public function __construct(
        int $orderId,
        string $orderNumber = 'FM-TEST-0001',
        string $status = 'paid',
        int $buyerId = 7,
        string $currency = 'USD',
        array $items = [],
    ) {
        $this->add($orderId, $orderNumber, $status, $buyerId, $currency, $items);
    }

    /**
     * Register another canned snapshot (status/buyer/items configurable).
     *
     * @param list<array<string, mixed>> $items
     */
    public function add(
        int $orderId,
        string $orderNumber,
        string $status,
        int $buyerId,
        string $currency,
        array $items,
    ): void {
        $snapshot = new OrderWithItems(
            $orderId,
            $orderNumber,
            [
                'id'             => $orderId,
                'order_number'   => $orderNumber,
                'buyer_id'       => $buyerId,
                'status'         => $status,
                'currency'       => $currency,
                'subtotal_minor' => 0,
                'discount_minor' => 0,
                'fee_minor'      => 0,
                'tax_minor'      => 0,
                'total_minor'    => 0,
                'idempotency_key' => 'test-idem-' . $orderId,
                'placed_at'      => '2026-12-18 12:00:00',
                'paid_at'        => $status === 'paid' ? '2026-12-18 12:05:00' : null,
            ],
            $items,
        );

        $this->byOrderId[$orderId]     = $snapshot;
        $this->byOrderNumber[$orderNumber] = $snapshot;
    }

    public function orderWithItems(int $orderId): ?OrderWithItems
    {
        return $this->byOrderId[$orderId] ?? null;
    }

    public function orderWithItemsByNumber(string $orderNumber): ?OrderWithItems
    {
        return $this->byOrderNumber[$orderNumber] ?? null;
    }

    /**
     * Frozen item fixture matching the OrderWithItems item-row contract.
     *
     * @param array<string, mixed> $licenseSnapshot decoded license snapshot payload
     *
     * @return array<string, mixed>
     */
    public static function item(
        int $orderItemId,
        int $productId,
        array $licenseSnapshot,
        int $unitPriceMinor = 1250000,
        ?int $assetVersionId = 41,
        int $quantity = 1,
    ): array {
        return [
            'id'                 => $orderItemId,
            'order_id'           => 0, // filled by add() consumers if needed
            'product_id'         => $productId,
            'product_slug'       => sprintf('product-%d', $productId),
            'product_display_name' => sprintf('Product %d', $productId),
            'creator_id'         => 3,
            'creator_display_name' => 'Fixture Creator',
            'license_option_id'  => 11,
            'license_snapshot'   => $licenseSnapshot,
            'asset_version_id'  => $assetVersionId,
            'unit_price_minor'  => $unitPriceMinor,
            'discount_minor'    => 0,
            'fee_minor'         => 0,
            'total_minor'       => $unitPriceMinor * $quantity,
            'quantity'          => $quantity,
        ];
    }

    /**
     * Standard frozen license_snapshot payload (template facts + version).
     *
     * @return array<string, mixed>
     */
    public static function licenseSnapshotPayload(
        int $templateId = 1,
        string $templateVersion = 'v1',
    ): array {
        return [
            'template_id'    => $templateId,
            'name'           => 'Desktop Commercial',
            'description'    => 'Fixture license terms — unlimited personal machines.',
            'template_version' => $templateVersion,
            'usage_limits'   => [
                ['kind' => 'desktop', 'limit' => 5],
            ],
        ];
    }
}
