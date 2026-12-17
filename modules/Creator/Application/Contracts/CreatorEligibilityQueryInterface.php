<?php

declare(strict_types=1);

namespace Modules\Creator\Application\Contracts;

/**
 * Cross-module read contract: creator eligibility (approved application
 * exists) — REA-MAP module inventory row Creator ("Creator eligibility
 * query"). Used by Catalog/Storefront to gate public catalog entries to
 * eligible creators (PRD invariant 1).
 *
 * Consumers resolve the implementation via `service('creatorEligibilityQuery')`
 * or Modules\Creator\Config\Services::creatorEligibilityQuery().
 *
 * @covers CRT-001 CRT-002
 */
interface CreatorEligibilityQueryInterface
{
    /**
     * True when an application of this user is approved (suspended or
     * rejected creators are NOT eligible).
     */
    public function isEligibleCreator(int $userId): bool;
}
