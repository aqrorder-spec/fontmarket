<?php

declare(strict_types=1);

namespace Modules\Settings\Domain\OperatingMode;

/**
 * One named preflight check outcome (MOM-05/06): the check's name, the
 * offending row count and a human-readable detail. blocked=true makes it
 * a blocker (§8.4: any unresolved condition blocks).
 *
 * @covers MOM-05 MOM-06
 */
final class PreflightCheck
{
    public function __construct(
        public readonly string $check,
        public readonly int $count,
        public readonly string $detail,
        public readonly bool $blocked = true,
    ) {
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            (string) $row['check'],
            (int) $row['count'],
            (string) $row['detail'],
            (bool) ($row['blocked'] ?? true),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'check'   => $this->check,
            'count'   => $this->count,
            'detail'  => $this->detail,
            'blocked' => $this->blocked,
        ];
    }
}
