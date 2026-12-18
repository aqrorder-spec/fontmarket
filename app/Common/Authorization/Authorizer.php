<?php

declare(strict_types=1);

namespace Common\Authorization;

/**
 * Authoritative authorization boundary (PRD §3.2, §27.5 RBAC-REQ-03).
 *
 * Usage inside an application use case:
 *
 *   $this->authorizer->requirePermission(Permissions::CATALOG_PRODUCTS_MANAGE);
 *   $this->authorizer->requireOwnership($product->creatorUserId());
 */
final class Authorizer
{
    public function __construct(private readonly ?ActorContext $context)
    {
    }

    public static function forActor(ActorContext $context): self
    {
        return new self($context);
    }

    public static function forGuest(): self
    {
        return new self(null);
    }

    public function context(): ?ActorContext
    {
        return $this->context;
    }

    public function can(string $permission): bool
    {
        return $this->context?->can($permission) ?? false;
    }

    /**
     * Deny-by-default; throws AuthorizationDeniedException (403 semantics).
     */
    public function requirePermission(string $permission): void
    {
        if (! $this->can($permission)) {
            throw AuthorizationDeniedException::forPermission($permission, $this->context);
        }
    }

    /**
     * Object-level ownership check (IDOR guard). Guests always fail.
     */
    public function requireOwnership(int $resourceOwnerId): void
    {
        if ($this->context === null || ! $this->context->owns($resourceOwnerId)) {
            throw AuthorizationDeniedException::forResource($this->context);
        }
    }

    /**
     * Convenience: permission OR ownership (e.g. admin may edit any product).
     */
    public function requirePermissionOrOwnership(string $permission, int $resourceOwnerId): void
    {
        if ($this->can($permission)) {
            return;
        }

        $this->requireOwnership($resourceOwnerId);
    }

    /**
     * UI capability flags must be derived from the same snapshot.
     *
     * @param list<string> $permissions
     * @return array<string, bool>
     */
    public function capabilityFlags(array $permissions): array
    {
        $flags = [];

        foreach ($permissions as $permission) {
            $flags['can' . str_replace(['.', '-', '_'], '', ucwords($permission, '.-_'))] = $this->can($permission);
        }

        return $flags;
    }
}
