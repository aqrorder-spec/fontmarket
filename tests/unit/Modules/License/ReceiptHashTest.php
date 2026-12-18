<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\License;

use Modules\License\Application\DTO\EntitlementDetail;
use Tests\Support\TestCase;

/**
 * License receipt verification-hash coverage (LIC-006, SHOULD; unit lane
 * per CONVENTIONS.md). Deterministic stability: the digest of the same
 * STORED facts (order_number | entitlement_id | template_version |
 * price_minor) must be identical across renders, and any changed input
 * fact must change the digest — that is the whole verifiability claim of
 * the receipt (checked against the order + the purchased terms version).
 *
 * @covers LIC-006
 */
final class ReceiptHashTest extends TestCase
{
    /**
     * @return array<string, mixed> joined detail row carrying the hash inputs
     */
    private function detailRow(
        string $orderNumber = 'FM-2026-0001',
        int $entitlementId = 61,
        ?string $templateVersion = 'v1',
        int $priceMinor = 1250000,
    ): array {
        return [
            'id'              => $entitlementId,
            'order_id'        => 5,
            'product_id'      => 201,
            'status'          => 'active',
            'status_reason'   => null,
            'granted_at'      => '2026-12-18 12:10:00',
            'product_display_name' => 'Product 201',
            'product_slug'    => 'product-201',
            'terms_snapshot'  => '{"name":"Desktop Commercial","template_version":"v1"}',
            'template_version' => $templateVersion,
            'currency'        => 'USD',
            'price_minor'     => $priceMinor,
            'order_number'    => $orderNumber,
            'paid_at'         => '2026-12-18 12:05:00',
            'asset_version_id' => 41,
        ];
    }

    public function testHashIsDeterministicAcrossRenders(): void
    {
        $first  = EntitlementDetail::fromRow($this->detailRow())->receiptHash;
        $second = EntitlementDetail::fromRow($this->detailRow())->receiptHash;

        $this->assertSame($first, $second);
        $this->assertSame(64, strlen($first), 'sha256 hex digest length.');
    }

    public function testHashMatchesTheDocumentedInputFormula(): void
    {
        $detail = EntitlementDetail::fromRow($this->detailRow());

        $expected = hash('sha256', implode('|', [
            'FM-2026-0001',
            '61',
            'v1',
            '1250000',
        ]));

        $this->assertSame($expected, $detail->receiptHash);
    }

    public function testNullTemplateVersionContributesAnEmptySegment(): void
    {
        $detail = EntitlementDetail::fromRow($this->detailRow(entitlementId: 62, templateVersion: null));

        $expected = hash('sha256', implode('|', ['FM-2026-0001', '62', '', '1250000']));

        $this->assertSame($expected, $detail->receiptHash);
    }

    public function testDifferentEntitlementIdChangesTheHash(): void
    {
        $first  = EntitlementDetail::fromRow($this->detailRow(entitlementId: 61))->receiptHash;
        $second = EntitlementDetail::fromRow($this->detailRow(entitlementId: 62))->receiptHash;

        $this->assertNotSame($first, $second);
    }

    public function testChangedPriceBasisChangesTheHash(): void
    {
        $first  = EntitlementDetail::fromRow($this->detailRow(priceMinor: 1250000))->receiptHash;
        $second = EntitlementDetail::fromRow($this->detailRow(priceMinor: 1300000))->receiptHash;

        $this->assertNotSame($first, $second);
    }

    public function testChangedTermsVersionChangesTheHash(): void
    {
        $first  = EntitlementDetail::fromRow($this->detailRow(templateVersion: 'v1'))->receiptHash;
        $second = EntitlementDetail::fromRow($this->detailRow(templateVersion: 'v2'))->receiptHash;

        $this->assertNotSame($first, $second);
    }

    public function testHashSurvivesTheViewModelRoundTrip(): void
    {
        $hash = EntitlementDetail::fromRow($this->detailRow())->receiptHash;

        $this->assertSame($hash, EntitlementDetail::fromRow($this->detailRow())->toArray()['receipt_hash']);
    }
}
