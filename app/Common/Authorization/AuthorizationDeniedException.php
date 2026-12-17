<?php

declare(strict_types=1);

namespace Common\Authorization;

use RuntimeException;

/**
 * 403-semantics denial. Response mapping lives in Presentation error
 * handling (PRD §27.5 rule 9: consistent 403/404 policy).
 */
final class AuthorizationDeniedException extends RuntimeException
{
    public static function forPermission(string $permission, ?ActorContext $context): self
    {
        $actor = $context?->userId === null ? 'guest' : ('user#' . $context->userId);

        return new self(sprintf('Permission denied: %s is not allowed for %s.', $permission, $actor));
    }

    public static function forResource(?ActorContext $context): self
    {
        $actor = $context?->userId === null ? 'guest' : ('user#' . $context->userId);

        return new self(sprintf('Object-level authorization failed: resource is not owned by %s.', $actor));
    }
}
