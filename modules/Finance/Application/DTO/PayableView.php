<?php

declare(strict_types=1);

namespace Modules\Finance\Application\DTO;

/**
 * One currency bucket of a creator's payable summary (creator sales page:
 * earnings minus everything already spoken for — invariant 10 display).
 *
 * @covers FIN-004
 */
final class PayableView
{
    public function __construct(
        public readonly int $creatorId,
        public readonly string $currency,
        public readonly int $payableMinor,
    ) {
    }

    /** @return array<string, mixed> ViewModel-safe payload */
    public function toArray(): array
    {
        return [
            'creator_id'    => $this->creatorId,
            'currency'      => $this->currency,
            'payable_minor' => $this->payableMinor,
        ];
    }
}
