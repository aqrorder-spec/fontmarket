<?php

declare(strict_types=1);

namespace Modules\Notification\Infrastructure;

use Modules\Identity\Application\Contracts\UserQueryInterface;

/**
 * Identity seam resolver for Notification: one guarded bridge to the frozen
 * cross-module contract Modules\Identity\Application\Contracts\
 * UserQueryInterface (buyer email lookup — PRD §8.3: other modules MUST NOT
 * read Identity-owned tables directly). Mirrors the License module's
 * OrderSnapshotProvider guarded-provider pattern; the class_exists guard is
 * hygiene because Identity is a wave-1 module and should always be present.
 *
 * PHP-level coupling is exactly this file: everything else in Notification
 * consumes the interface only (tests fake it).
 */
final class UserQueryProvider
{
    /** Identity module services registrar (wave-1). */
    private const IDENTITY_SERVICES = 'Modules\\Identity\\Config\\Services';

    public static function userQuery(): UserQueryInterface
    {
        if (! self::identityInstalled()) {
            throw new \RuntimeException(
                'The Identity module services (userQuery) are not registered; '
                . 'Notification email dispatch requires the Identity module (wave-1 sibling) '
                . 'for recipient address resolution. The dispatch handler degrades to a '
                . 'logged failure and the outbox row is retried with backoff.',
            );
        }

        /** @var UserQueryInterface $query */
        $query = \Modules\Identity\Config\Services::userQuery();

        return $query;
    }

    /** True when the Identity module's services registrar is installed. */
    public static function identityInstalled(): bool
    {
        return class_exists(self::IDENTITY_SERVICES)
            && method_exists(self::IDENTITY_SERVICES, 'userQuery');
    }
}
