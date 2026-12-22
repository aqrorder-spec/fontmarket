<?php

declare(strict_types=1);

namespace Modules\Engagement\Application\Contracts;

use Modules\Engagement\Application\DTO\ReviewEligibilityResult;

/**
 * Cross-module verified-purchase eligibility contract (PRD §6.11: "Buyer
 * hanya dapat memberikan review sesuai purchase/eligibility policy yang
 * disahkan"; ADR-0026 §2).
 *
 * The implementation resolves through the License module's frozen
 * EntitlementQueryInterface seam (findActiveForProduct — an ACTIVE
 * entitlement only exists after License issuance on a paid order):
 * pending/failed payments never qualify, cart contents and
 * client-claimed order ids are never consulted, and there is NO fake
 * entitlement implementation in production. The Application/Contracts
 * placement follows CONVENTIONS.md ("Application/Contract for
 * cross-module" — License's own EntitlementQueryInterface pattern).
 *
 * Consumers: SubmitReview (hard floor) and the reviews page capability
 * flags (cosmetic — the command re-checks on submit).
 *
 * @covers ENG-001
 */
interface ReviewEligibilityQueryInterface
{
    /**
     * Eligibility of one buyer to review one product.
     */
    public function check(int $buyerId, int $productId): ReviewEligibilityResult;
}
