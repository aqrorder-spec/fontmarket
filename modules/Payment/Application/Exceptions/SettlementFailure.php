<?php

declare(strict_types=1);

namespace Modules\Payment\Application\Exceptions;

use RuntimeException;
use Throwable;

/**
 * Typed settlement failure (session-19, F-09): every non-confirmed
 * settlement outcome — never translated into success by any caller.
 *
 * Kinds (the commit's three-valued outcome plus the effect phase):
 *
 *   TRANSACTION_NOT_OPENED — transBegin() returned false; no writes were
 *                            performed;
 *   EFFECT_FAILURE          — a settlement write/effect threw; the
 *                            transaction was rolled back (guaranteed
 *                            uncommitted);
 *   COMMIT_REFUSED          — transCommit() returned false (e.g. the MySQL
 *                            deadlock-1213 path where the server already
 *                            rolled back); NOT committed;
 *   COMMIT_AMBIGUOUS        — the commit call itself threw; the outcome
 *                            may have landed; reported as failed, never
 *                            claimed as rolled back and never claimed as
 *                            synchronized.
 */
final class SettlementFailure extends RuntimeException
{
    public const TRANSACTION_NOT_OPENED = 'transaction-not-opened';

    public const EFFECT_FAILURE = 'effect-failure';

    public const COMMIT_REFUSED = 'commit-refused';

    public const COMMIT_AMBIGUOUS = 'commit-ambiguous';

    private function __construct(
        public readonly string $kind,
        string $message,
        public readonly ?Throwable $previous,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public static function transactionNotOpened(string $context): self
    {
        return new self(
            self::TRANSACTION_NOT_OPENED,
            sprintf('[payment] settlement transaction could not be opened (%s); no writes performed.', $context),
            null,
        );
    }

    public static function effectFailure(string $context, Throwable $failure): self
    {
        return new self(
            self::EFFECT_FAILURE,
            sprintf('[payment] settlement effect failure for %s: %s — rolled back.', $context, $failure->getMessage()),
            $failure,
        );
    }

    public static function commitRefused(string $context): self
    {
        return new self(
            self::COMMIT_REFUSED,
            sprintf(
                '[payment] settlement commit refused for %s (transCommit returned false — server rolled the transaction back); NOT synchronized.',
                $context,
            ),
            null,
        );
    }

    public static function commitAmbiguous(string $context, Throwable $failure): self
    {
        return new self(
            self::COMMIT_AMBIGUOUS,
            sprintf(
                '[payment] settlement commit outcome unknown for %s (commit call threw: %s); reported failed — never claimed synchronized nor rolled back.',
                $context,
                $failure->getMessage(),
            ),
            $failure,
        );
    }
}
