<?php

declare(strict_types=1);

namespace Modules\Creator\Infrastructure;

use Modules\Creator\Application\Contracts\CreatorGroupGranterInterface;

/**
 * Hands the grant to Identity's own command (PRD AUTH-005: the privilege
 * change is Identity's, audited by it). Creator never touches Shield tables.
 */
final class IdentityCreatorGroupGranter implements CreatorGroupGranterInterface
{
    public function grant(int $userId): bool
    {
        return \Modules\Identity\Config\Services::grantCreatorGroup()->handle($userId);
    }
}
