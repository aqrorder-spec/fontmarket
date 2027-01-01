<?php

declare(strict_types=1);

namespace Modules\Identity\Domain\Exceptions;

use RuntimeException;

/**
 * A concurrent issue landed the pending token for this (user, purpose)
 * first (PM-RIDER-03, PM-AUD-05 §2.4 — the S1 anchor).
 *
 * Two requests that both pass deletePending's free answer and both
 * insert: the pending_token_key anchor leaves exactly one pending row;
 * the loser's insert answers this typed refusal (the CRE-01 recipe —
 * the UniqueKeyViolation classification on both CI4 shapes, verified by
 * the repository's own re-read). The issue path treats it as the
 * surface's own generic outcome (log + the same user-visible message —
 * the winner's email went out; no enumeration change, no 500).
 */
final class IdentityTokenAlreadyPending extends RuntimeException
{
    public static function forUser(int $userId, string $purpose): self
    {
        return new self(sprintf('A pending %s token for user %d was issued concurrently.', $purpose, $userId));
    }
}
