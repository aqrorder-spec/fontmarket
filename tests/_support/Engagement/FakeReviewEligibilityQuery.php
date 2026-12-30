<?php

declare(strict_types=1);

namespace Tests\Support\Engagement;

use Modules\Engagement\Application\Contracts\ReviewEligibilityQueryInterface;
use Modules\Engagement\Application\DTO\ReviewEligibilityResult;

/**
 * Canned eligibility results for the Engagement unit lane: a set of
 * (buyerId, productId) pairs that carry an ACTIVE entitlement. Every
 * other pair resolves noActiveEntitlement — the same refusal the real
 * License seam produces (ADR-0026 §2).
 */
final class FakeReviewEligibilityQuery implements ReviewEligibilityQueryInterface
{
    /** @var array<int, list<int>> buyerId => entitled product ids */
    private array $entitled = [];

    /** @var int PM-RIDER-01 (PM4-ENG-02): check() call counter — proves shape-first saves the License read. */
    public int $checks = 0;

    /**
     * @param array<int, list<int>> $entitled buyerId => product ids
     */
    public function __construct(array $entitled = [])
    {
        $this->entitled = $entitled;
    }

    public function entitle(int $buyerId, int $productId): void
    {
        $this->entitled[$buyerId][] = $productId;
    }

    public function check(int $buyerId, int $productId): ReviewEligibilityResult
    {
        $this->checks++;

        return in_array($productId, $this->entitled[$buyerId] ?? [], true)
            ? ReviewEligibilityResult::eligible(900 + $buyerId)
            : ReviewEligibilityResult::noActiveEntitlement();
    }
}
