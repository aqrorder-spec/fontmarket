<?php

declare(strict_types=1);

namespace Modules\Settings\Domain\OperatingMode;

/**
 * The mode-transition state machine statuses (MOM-05/06 — the SSOT §8.1):
 *
 *     PREFLIGHT -> AWAITING_APPROVAL -> APPROVED -> EXECUTING -> COMPLETED
 *                \-> BLOCKED                        \-> FAILED
 *
 * CANCELLED applies before execution. Terminal states are immutable —
 * correction requires a NEW transition record (§8.1's own rule).
 *
 * @covers MOM-05 MOM-06
 */
enum ModeTransitionStatus: string
{
    case DRAFT = 'DRAFT';
    case PREFLIGHT = 'PREFLIGHT';
    case AWAITING_APPROVAL = 'AWAITING_APPROVAL';
    case BLOCKED = 'BLOCKED';
    case APPROVED = 'APPROVED';
    case EXECUTING = 'EXECUTING';
    case COMPLETED = 'COMPLETED';
    case FAILED = 'FAILED';
    case CANCELLED = 'CANCELLED';

    /** The explicit allowed-map (Common\State\TransitionGuard::assert input). */
    public const MAP = [
        'DRAFT'            => ['PREFLIGHT', 'CANCELLED'],
        'PREFLIGHT'        => ['AWAITING_APPROVAL', 'BLOCKED', 'CANCELLED'],
        'AWAITING_APPROVAL' => ['APPROVED', 'CANCELLED'],
        'APPROVED'         => ['EXECUTING', 'CANCELLED'],
        'EXECUTING'        => ['COMPLETED', 'FAILED'],
        'BLOCKED'          => [],
        'COMPLETED'        => [],
        'FAILED'           => [],
        'CANCELLED'        => [],
    ];

    /** @var list<string> */
    public const TERMINAL = ['BLOCKED', 'COMPLETED', 'FAILED', 'CANCELLED'];

    /** @return list<string> the statuses a new transition record may be requested in */
    public static function openStatuses(): array
    {
        return ['PREFLIGHT', 'AWAITING_APPROVAL', 'APPROVED', 'EXECUTING'];
    }

    public function isTerminal(): bool
    {
        return in_array($this->value, self::TERMINAL, true);
    }
}
