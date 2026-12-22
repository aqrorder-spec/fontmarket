<?php

declare(strict_types=1);

namespace Modules\Engagement\Application\DTO;

/**
 * Verified-purchase eligibility outcome (ADR-0026 §2): the SubmitReview
 * command refuses ineligible buyers with a machine-readable reason; the
 * presentation layer maps it to a safe buyer message. The entitlement
 * read itself runs through the License module's frozen
 * EntitlementQueryInterface seam (findActiveForProduct).
 *
 * @covers ENG-001
 */
final class ReviewEligibilityResult
{
    /** Eligibility refusal reasons (machine-readable). */
    public const REASON_ELIGIBLE    = 'eligible';
    public const REASON_NO_ENTITLEMENT = 'no_active_entitlement';

    private function __construct(
        public readonly bool $eligible,
        public readonly string $reason,
        public readonly ?int $entitlementId,
    ) {
    }

    public static function eligible(?int $entitlementId): self
    {
        return new self(true, self::REASON_ELIGIBLE, $entitlementId);
    }

    public static function noActiveEntitlement(): self
    {
        return new self(false, self::REASON_NO_ENTITLEMENT, null);
    }

    /** @return array<string, mixed> ViewModel-safe payload */
    public function toArray(): array
    {
        return [
            'eligible'       => $this->eligible,
            'reason'         => $this->reason,
            'entitlement_id' => $this->entitlementId,
        ];
    }
}
