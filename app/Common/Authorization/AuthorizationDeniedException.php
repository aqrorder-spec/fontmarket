<?php

declare(strict_types=1);

namespace Common\Authorization;

use CodeIgniter\Exceptions\HTTPExceptionInterface;
use RuntimeException;

/**
 * 403-semantics denial — PM5-REM-02 (PM-AUD-05 PM5-ADM-03): the
 * exception itself carries the HTTP status (code 403 + the
 * CodeIgniter HTTPExceptionInterface), so every present and future
 * UNCAUGHT denial renders 403 through the production renderer
 * (Exceptions::determineCodes reads getCode() on the interface arm;
 * vendor/…/Debug/Exceptions.php:468-474) — never a 500. The sibling
 * catch arms in the controllers are untouched.
 */
final class AuthorizationDeniedException extends RuntimeException implements HTTPExceptionInterface
{
    public static function forPermission(string $permission, ?ActorContext $context): self
    {
        $actor = $context?->userId === null ? 'guest' : ('user#' . $context->userId);

        return new self(sprintf('Permission denied: %s is not allowed for %s.', $permission, $actor), 403);
    }

    public static function forResource(?ActorContext $context): self
    {
        $actor = $context?->userId === null ? 'guest' : ('user#' . $context->userId);

        return new self(sprintf('Object-level authorization failed: resource is not owned by %s.', $actor), 403);
    }
}
