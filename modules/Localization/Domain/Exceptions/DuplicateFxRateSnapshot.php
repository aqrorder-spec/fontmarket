<?php

declare(strict_types=1);

namespace Modules\Localization\Domain\Exceptions;

use RuntimeException;

/**
 * The natural key (source, base, quote, valid_from) already has a row —
 * the append-only discipline's own collision, classified from BOTH CI4
 * shapes (the thrown DatabaseException through UniqueKeyViolation and
 * the silent insert-false arm, each verified by the repository's own
 * re-read — the CRE-01/A7 recipe). Supersession is a NEW row with a
 * later valid_from, never an UPDATE.
 */
final class DuplicateFxRateSnapshot extends RuntimeException
{
    public static function forKey(string $source, string $base, string $quote, string $validFrom): self
    {
        return new self(sprintf(
            'An FX snapshot already exists for source %s, pair %s/%s, window-open %s — supersede it with a NEW snapshot (a later valid_from), never an update.',
            $source,
            strtoupper($base),
            strtoupper($quote),
            $validFrom,
        ));
    }
}
