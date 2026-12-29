<?php

declare(strict_types=1);

namespace Tests\Support\Creator;

use Modules\Creator\Application\Contracts\CreatorGroupGranterInterface;

/**
 * Test double for the creator group grant seam (PM5-REM-01): records every
 * grant for assertions; optionally fails the way a broken groups table does.
 */
final class SpyCreatorGroupGranter implements CreatorGroupGranterInterface
{
    /** @var list<int> */
    public array $grants = [];

    public function __construct(public readonly bool $granted = true)
    {
    }

    public function grant(int $userId): bool
    {
        $this->grants[] = $userId;

        return $this->granted;
    }
}
