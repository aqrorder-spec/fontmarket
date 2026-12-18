<?php

declare(strict_types=1);

namespace Modules\Creator\Application\Queries;

use Modules\Creator\Application\Contracts\CreatorEligibilityQueryInterface;
use Modules\Creator\Domain\Contracts\CreatorApplicationRepositoryInterface;

/**
 * Cross-module read implementation: creator eligibility (approved
 * application exists). Resolved as shared service
 * `service('creatorEligibilityQuery')`.
 *
 * @covers CRT-001
 */
final class CreatorEligibilityQuery implements CreatorEligibilityQueryInterface
{
    public function __construct(private readonly CreatorApplicationRepositoryInterface $applications)
    {
    }

    public function isEligibleCreator(int $userId): bool
    {
        return $this->applications->existsApprovedForUser($userId);
    }
}
