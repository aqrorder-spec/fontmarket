<?php

declare(strict_types=1);

namespace Modules\Delivery\Domain\Exceptions;

/**
 * Download grant TTL elapsed (STR-008 short-TTL hygiene): thrown from the
 * redemption flow after the lazy issued -> expired transition (row marked
 * + event recorded) so the buyer can request fresh access.
 *
 * @covers STR-008
 */
final class GrantExpired extends \RuntimeException
{
    public static function forRef(string $grantRef): self
    {
        return new self(sprintf('Download grant "%s" expired; request fresh access from your library.', $grantRef));
    }
}
