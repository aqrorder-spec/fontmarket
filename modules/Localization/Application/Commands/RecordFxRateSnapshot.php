<?php

declare(strict_types=1);

namespace Modules\Localization\Application\Commands;

use Common\Authorization\ActorContext;
use Common\Authorization\AuthorizationDeniedException;
use Common\Authorization\Authorizer;
use Common\Authorization\Permissions;
use Common\Contracts\AuditWriterInterface;
use Common\Contracts\OutboxInterface;
use Common\Time\Clock;
use Common\Tx\AtomicTransaction;
use Modules\Localization\Domain\Contracts\FxRateSnapshotRepositoryInterface;
use Modules\Localization\Domain\Entities\FxRateSnapshot;
use Modules\Localization\Domain\Events\FxRateSnapshotRecorded;
use Modules\Localization\Domain\Exceptions\InvalidFxRate;
use Modules\Localization\Domain\Exceptions\UnsupportedFxPair;
use Modules\Localization\Domain\FxRatePolicy;

/**
 * Record one FX snapshot (DEC-022 ratified 2027-01-02; the operator
 * surface behind `spark localization:record-rate`).
 *
 * The rate is operator-entered mid-rate (the documented reference: Bank
 * Indonesia — NO external rate API, zero credentials). The append, the
 * outbox event and the audit row land inside ONE AtomicTransaction
 * (invariant 15); the natural-key collision answers the typed
 * DuplicateFxRateSnapshot (the repository classifies both CI4 shapes);
 * the pair validation refuses outside the closed set (ADR-0024) —
 * everything fail-closed, never a silent fallback (WO §5.1).
 *
 * @covers LOC-001 DEC-022
 */
final class RecordFxRateSnapshot
{
    public function __construct(
        private readonly FxRateSnapshotRepositoryInterface $snapshots,
        private readonly OutboxInterface $outbox,
        private readonly AuditWriterInterface $audit,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @throws AuthorizationDeniedException missing localization.fx-rates.manage
     * @throws UnsupportedFxPair            pair outside the closed set / self-pair
     * @throws InvalidFxRate               malformed rate/source/window
     * @throws \Modules\Localization\Domain\Exceptions\DuplicateFxRateSnapshot
     */
    public function handle(
        ActorContext $actor,
        string $source,
        string $base,
        string $quote,
        string $rate,
        string $validFrom,
        ?string $validUntil = null,
    ): FxRateSnapshot {
        Authorizer::forActor($actor)->requirePermission(Permissions::LOCALIZATION_FX_RATES_MANAGE);

        $source = trim($source);
        $base = strtoupper(trim($base));
        $quote = strtoupper(trim($quote));

        if ($source === '' || strlen($source) > 64) {
            throw InvalidFxRate::forSource($source);
        }

        if ($base === $quote
            || !in_array($base, \Common\Money\SupportedCurrencies::ALL, true)
            || !in_array($quote, \Common\Money\SupportedCurrencies::ALL, true)) {
            throw UnsupportedFxPair::forPair($base, $quote);
        }

        $rateScaled = FxRatePolicy::parseScaled($rate);

        $from = $this->normalizeDateTime($validFrom);

        if ($from === null) {
            throw InvalidFxRate::forWindow('valid_from must be a valid date-time (Y-m-d H:i:s).');
        }

        $until = null;

        if ($validUntil !== null && trim($validUntil) !== '') {
            $until = $this->normalizeDateTime(trim($validUntil));

            if ($until === null) {
                throw InvalidFxRate::forWindow('valid_until must be a valid date-time (Y-m-d H:i:s).');
            }

            if ($until <= $from) {
                throw InvalidFxRate::forWindow('valid_until must be after valid_from.');
            }
        }

        $snapshot = new FxRateSnapshot(
            $source,
            $base,
            $quote,
            $rateScaled,
            $from,
            $until,
            $actor->userId,
            $this->clock->nowString(),
        );

        return AtomicTransaction::run(
            'fx_rate_snapshots#' . $base . $quote,
            function () use ($snapshot, $actor): FxRateSnapshot {
                $stored = $this->snapshots->add($snapshot);

                $this->outbox->append(new FxRateSnapshotRecorded(
                    (int) ($stored->id ?? 0),
                    $stored->source,
                    $stored->baseCurrency,
                    $stored->quoteCurrency,
                    $stored->rateScaled,
                    $stored->validFrom,
                    $stored->validUntil,
                    $stored->recordedBy,
                ));

                $this->audit->record(
                    'localization.fx_rate_recorded',
                    'fx_rate_snapshot',
                    (int) ($stored->id ?? 0),
                    [
                        'source'         => $stored->source,
                        'base_currency'  => $stored->baseCurrency,
                        'quote_currency' => $stored->quoteCurrency,
                        'rate_scaled'    => $stored->rateScaled,
                        'valid_from'     => $stored->validFrom,
                        'valid_until'    => $stored->validUntil,
                        'recorded_by'    => $actor->userId,
                        'correlation_id' => $actor->correlationId,
                    ],
                );

                return $stored;
            },
        );
    }

    private function normalizeDateTime(string $value): ?string
    {
        $value = trim($value);

        if ($value === '') {
            return null;
        }

        $parsed = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $value);

        return $parsed === false ? null : $parsed->format('Y-m-d H:i:s');
    }
}
