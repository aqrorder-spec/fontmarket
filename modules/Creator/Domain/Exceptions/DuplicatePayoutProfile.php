<?php

declare(strict_types=1);

namespace Modules\Creator\Domain\Exceptions;

use RuntimeException;

/**
 * A concurrent save landed the profile for this user first (PM-RIDER-03,
 * PM-AUD-05 PM5-CRE-04(a) — the select-then-upsert race on
 * creator_payout_profiles' UNIQUE(user_id)).
 *
 * Two connections that both read "no existing row" and both insert: the
 * anchor leaves exactly one row; the loser's insert answers this typed
 * refusal (the CRE-01 recipe — the UniqueKeyViolation classification on
 * both CI4 shapes, verified by the repository's own re-read). Fail-
 * closed: the caller surfaces a generic retry message; the existing row
 * is the winner's write.
 */
final class DuplicatePayoutProfile extends RuntimeException
{
    public static function forUser(int $userId): self
    {
        return new self(sprintf('A payout profile for user %d was saved concurrently; retry to load the saved profile.', $userId));
    }
}
