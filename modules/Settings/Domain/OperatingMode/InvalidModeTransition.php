<?php

declare(strict_types=1);

namespace Modules\Settings\Domain\OperatingMode;

use Common\Marketplace\OperatingMode;
use Common\State\InvalidTransitionException;

final class InvalidModeTransition extends \RuntimeException
{
    public static function noOp(OperatingMode $mode): self
    {
        return new self(sprintf(
            '[marketplace] the requested transition is a no-op: the active mode is already %s.',
            $mode->value,
        ));
    }

    public static function openTransitionExists(int $openTransitionId): self
    {
        return new self(sprintf(
            '[marketplace] transition %d is still open (the state machine serializes one transition at a time); '
            . 'cancel it or let it complete before requesting another.',
            $openTransitionId,
        ));
    }

    public static function makerChecker(int $transitionId): self
    {
        return new self(sprintf(
            '[marketplace] transition %d: the requesting and approving actor must be DIFFERENT users (maker-checker, the SSOT §9).',
            $transitionId,
        ));
    }

    public static function notAwaitingApproval(int $transitionId, string $status): self
    {
        return new self(sprintf(
            '[marketplace] transition %d is in state %s — only AWAITING_APPROVAL transitions can be approved.',
            $transitionId,
            $status,
        ));
    }

    public static function notApproved(int $transitionId, string $status): self
    {
        return new self(sprintf(
            '[marketplace] transition %d is in state %s — only APPROVED transitions can be executed.',
            $transitionId,
            $status,
        ));
    }

    public static function immutableTerminal(int $transitionId, string $status): self
    {
        return new self(sprintf(
            '[marketplace] transition %d is terminal (%s) — correction requires a NEW transition record (the SSOT §8.1).',
            $transitionId,
            $status,
        ));
    }

    public static function fromGuard(InvalidTransitionException $cause): self
    {
        return new self(
            sprintf('[marketplace] %s', $cause->getMessage()),
            0,
            $cause,
        );
    }
}
