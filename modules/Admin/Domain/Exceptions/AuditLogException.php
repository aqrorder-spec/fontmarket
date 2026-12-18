<?php

declare(strict_types=1);

namespace Modules\Admin\Domain\Exceptions;

use RuntimeException;

/**
 * Admin module domain failure base (ADM).
 *
 * Kept minimal: the audit pipeline deliberately does NOT wrap storage
 * failures — insert errors propagate so they roll back WITH the caller's
 * transaction (invariant 13/15 analogue, see DatabaseAuditWriter). This
 * exception exists for domain-level contract violations surfaced by the
 * read side.
 */
class AuditLogException extends RuntimeException
{
}
