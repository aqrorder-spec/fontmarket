<?php

declare(strict_types=1);

namespace Modules\Settings\Domain\Contracts;

use Common\Marketplace\OperatingMode;
use Modules\Settings\Domain\OperatingMode\TransitionPreflight;

/**
 * The mode-transition preflight (MOM-05/06 — the SSOT §8.3 single→multi
 * and §8.4 multi→single check families) over the REAL tables of this
 * repository. Production credential items are recorded as
 * PRODUCTION_VERIFICATION_REQUIRED and never marked passed on mocks.
 */
interface ModeTransitionPreflightInterface
{
    public function run(OperatingMode $from, OperatingMode $to): TransitionPreflight;
}
