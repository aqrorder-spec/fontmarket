<?php

declare(strict_types=1);

namespace Common\Authorization;

/**
 * Request-scoped actor snapshot (PRD §27.5, RBAC-REQ-01).
 *
 * Built exactly once per request (or queue job) by ActorContextFactory and
 * consumed by every use case through the Authorizer. Views only ever see
 * capability flags derived from it - never permission re-resolution.
 */
final class ActorContext
{
    /**
     * @param list<string>     $groups      Shield group names (buyer/creator/...)
     * @param list<string>     $permissions Effective permission snapshot
     * @param non-empty-string $correlationId
     */
    public function __construct(
        public readonly ?int $userId,
        public readonly string $email,
        public readonly array $groups,
        public readonly array $permissions,
        public readonly string $correlationId,
    ) {
    }

    public function isGuest(): bool
    {
        return $this->userId === null;
    }

    public function hasGroup(string $group): bool
    {
        return in_array($group, $this->groups, true);
    }

    public function can(string $permission): bool
    {
        if ($this->isGuest()) {
            return $permission === Permissions::CATALOG_PUBLIC_READ;
        }

        return in_array($permission, $this->permissions, true)
            || in_array('*', $this->permissions, true);
    }

    /**
     * Object-level ownership check (PRD §3.2, RBAC-REQ-04): guests never own.
     */
    public function owns(int $resourceOwnerId): bool
    {
        return $this->userId !== null && $this->userId === $resourceOwnerId;
    }
}
