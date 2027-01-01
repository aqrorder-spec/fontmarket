<?php

declare(strict_types=1);

namespace Modules\Settings\Application\OperatingMode;

use RuntimeException;

/**
 * Internal marker: the executor's publication CAS raced — the atomic
 * boundary rolled back WHOLESALE (nothing partial). The executor
 * converts it to a typed VERSION_CONFLICT failure.
 *
 * @internal
 */
final class VersionRacedMarker extends RuntimeException
{
}
