<?php

declare(strict_types=1);

namespace Modules\Finance\Domain\Exceptions;

use RuntimeException;

/**
 * Commission rule row not found (admin config management — the rules table
 * ships EMPTY per DEC-010, so lookups resolve to the code default instead
 * of raising this for settlement; this exception is reserved for by-id
 * mutations of a rule that disappeared).
 *
 * @covers FIN-001
 */
final class CommissionRuleNotFound extends RuntimeException
{
    public static function forId(int $ruleId): self
    {
        return new self(sprintf('Commission rule #%d was not found.', $ruleId));
    }
}
