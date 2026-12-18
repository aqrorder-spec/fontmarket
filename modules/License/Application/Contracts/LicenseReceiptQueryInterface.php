<?php

declare(strict_types=1);

namespace Modules\License\Application\Contracts;

/**
 * Cross-module license receipt read contract (LIC-006, SHOULD-grade).
 *
 * Receipt = the verifiable license proof document:
 *   - entitlement identity + current status;
 *   - order number/status/totals (paid basis);
 *   - the frozen item + license terms snapshot (template name, description,
 *     usage limits, template_version);
 *   - verification hash = hash('sha256',
 *       order_number|entitlement_id|template_version|price_minor)
 *     recomputed from STORED columns — deterministic, stable across
 *     re-renders, and checkable against the order + the purchased terms
 *     version (LIC-006 acceptance).
 *
 * Grade note: SHOULD per PRD; the hash is a deterministic digest binding
 * the receipt to stored purchase facts — NO PKI signature, NO
 * tamper-proof claim against forged documents, and no external
 * verifiability claim. Receipt rows are read-only views over committed
 * facts; nothing is persisted at receipt time.
 *
 * @covers LIC-006
 */
interface LicenseReceiptQueryInterface
{
    /**
     * Full receipt ViewModel for the buyer's own entitlement; null when the
     * entitlement is absent or NOT owned by the buyer (LIC-004 scoping
     * applies to receipts too — a receipt is buyer-scoped evidence).
     *
     * @return array<string, mixed>|null receipt view data (entitlement, order,
     *                                    item snapshot, license terms, verification hash)
     */
    public function receiptFor(int $buyerId, int $entitlementId): ?array;
}
