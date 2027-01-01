<?php

declare(strict_types=1);

namespace Modules\Localization\Application\Queries;

use Common\Money\SupportedCurrencies;
use Common\Time\Clock;
use Modules\Localization\Domain\Contracts\FxRateSnapshotRepositoryInterface;
use Modules\Localization\Domain\Entities\FxRateSnapshot;
use Modules\Localization\Domain\Exceptions\MissingFxRate;
use Modules\Localization\Domain\Exceptions\StaleFxRate;
use Modules\Localization\Domain\Exceptions\UnsupportedFxPair;

/**
 * Resolve the effective FX rate for a pair (LOC-002's read half; the
 * consumer seam the checkout rate-lock rides at IDR activation).
 *
 * Fail-closed with three TYPED refusals, never a silent fallback
 * (DEC-022 / WO §5.1): UnsupportedFxPair (outside the closed set or a
 * self-pair), MissingFxRate (no row at the resolve time), StaleFxRate
 * (the freshest row's operator-entered window expired). The freshest
 * row with valid_from <= now wins (supersession by later window-open).
 */
final class ResolveFxRate
{
    public function __construct(
        private readonly FxRateSnapshotRepositoryInterface $snapshots,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @throws UnsupportedFxPair
     * @throws MissingFxRate
     * @throws StaleFxRate
     */
    public function handle(string $base, string $quote): FxRateSnapshot
    {
        $base = strtoupper(trim($base));
        $quote = strtoupper(trim($quote));

        if ($base === $quote
            || !in_array($base, SupportedCurrencies::ALL, true)
            || !in_array($quote, SupportedCurrencies::ALL, true)) {
            throw UnsupportedFxPair::forPair($base, $quote);
        }

        $asOf = $this->clock->nowString();

        $snapshot = $this->snapshots->findLatest($base, $quote, $asOf);

        if ($snapshot === null) {
            throw MissingFxRate::forPair($base, $quote);
        }

        if (! $snapshot->effectiveAt($asOf)) {
            throw StaleFxRate::forPair($base, $quote, (string) $snapshot->validUntil);
        }

        return $snapshot;
    }
}
