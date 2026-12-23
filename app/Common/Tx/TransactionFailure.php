<?php

declare(strict_types=1);

namespace Common\Tx;

use Throwable;

/**
 * Typed three-valued-commit failure (audit TXN-001, wave 3; ADR-0029).
 *
 * Carried by `AtomicTransaction::run()`; every arm that is NOT the
 * plain "effects closure threw" case surfaces through this type, so a
 * caller can distinguish:
 *
 *   - notOpened        — the boundary never opened, zero writes;
 *   - silentFailure    — a statement failed silently (transStatus
 *                        flagged); rolled back, never committed;
 *   - commitRefused    — the server refused the commit (deadlock path,
 *                        already rolled back server-side); definitively
 *                        NOT committed;
 *   - commitAmbiguous  — the commit attempt itself threw; the outcome
 *                        may have landed (never claim either way);
 *                        the original cause is chained.
 *
 * The effects-phase original exception is deliberately NOT wrapped: it
 * propagates unchanged (domain exception types stay observable), so this
 * class only exists for the transaction-mechanics arms.
 *
 * @covers TXN-001
 */
final class TransactionFailure extends \RuntimeException
{
    private function __construct(
        public readonly string $transactionContext,
        string $message,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    /** The boundary could not be opened — zero writes happened. */
    public static function notOpened(string $context): self
    {
        return new self($context, sprintf('[tx:%s] the transaction boundary could not be opened.', $context));
    }

    /** A statement failed silently (transStatus flagged) — rolled back, never committed. */
    public static function silentFailure(string $context): self
    {
        return new self($context, sprintf('[tx:%s] a statement failed silently; the transaction was rolled back.', $context));
    }

    /** The server refused the commit (already rolled back server-side) — definitively not committed. */
    public static function commitRefused(string $context): self
    {
        return new self($context, sprintf('[tx:%s] the commit was refused; the transaction is not committed.', $context));
    }

    /** The commit attempt threw — the outcome may have landed; never claimed either way. */
    public static function commitAmbiguous(string $context, Throwable $cause): self
    {
        return new self(
            $context,
            sprintf('[tx:%s] the commit attempt threw; the outcome is ambiguous. cause: %s', $context, $cause->getMessage()),
            $cause,
        );
    }

    /** The chained cause of a commitAmbiguous outcome (null otherwise). */
    public function cause(): ?Throwable
    {
        return $this->getPrevious();
    }
}
