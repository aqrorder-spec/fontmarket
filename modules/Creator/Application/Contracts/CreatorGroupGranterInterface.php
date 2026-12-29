<?php

declare(strict_types=1);

namespace Modules\Creator\Application\Contracts;

/**
 * The `creator` group grant that belongs to an approval (PM5-REM-01, PM-AUD-05
 * finding PM5-IDN-01). Called INSIDE the decision transaction: a failed grant
 * fails the decision.
 */
interface CreatorGroupGranterInterface
{
    /** @return bool TRUE when newly granted, FALSE when already present */
    public function grant(int $userId): bool;
}
