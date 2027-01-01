<?php

declare(strict_types=1);

namespace Modules\Localization\Infrastructure\Repositories;

use Common\Persistence\UniqueKeyViolation;
use Modules\Localization\Domain\Contracts\FxRateSnapshotRepositoryInterface;
use Modules\Localization\Domain\Entities\FxRateSnapshot;
use Modules\Localization\Domain\Exceptions\DuplicateFxRateSnapshot;

/**
 * The append-only FX snapshot store over the shared connection (the
 * QueryBuilder shapes keep the DBPrefix correct — never raw SQL).
 *
 * add() classifies the natural-key collision on BOTH CI4 shapes (the
 * CRE-01/A7 recipe): the thrown DatabaseException through
 * UniqueKeyViolation::onTable('fx_rate_snapshots'), and the silent
 * insert-false arm — each verified by the repository's own re-read
 * (findByNaturalKey) before the typed refusal leaves.
 */
final class DatabaseFxRateSnapshotRepository implements FxRateSnapshotRepositoryInterface
{
    public function add(FxRateSnapshot $snapshot): FxRateSnapshot
    {
        $builder = db()->table('fx_rate_snapshots');

        $inserted = null;

        try {
            $inserted = $builder->insert($snapshot->toRow());
        } catch (\Throwable $failure) {
            if (UniqueKeyViolation::onTable($failure, 'fx_rate_snapshots')) {
                if ($this->findByNaturalKey(
                    $snapshot->source,
                    $snapshot->baseCurrency,
                    $snapshot->quoteCurrency,
                    $snapshot->validFrom,
                ) !== null) {
                    throw DuplicateFxRateSnapshot::forKey(
                        $snapshot->source,
                        $snapshot->baseCurrency,
                        $snapshot->quoteCurrency,
                        $snapshot->validFrom,
                    );
                }
            }

            throw $failure;
        }

        // The silent shape: CI4 answers false without throwing — the same
        // re-read verification, the same typed refusal.
        if ($inserted === false
            && $this->findByNaturalKey(
                $snapshot->source,
                $snapshot->baseCurrency,
                $snapshot->quoteCurrency,
                $snapshot->validFrom,
            ) !== null
        ) {
            throw DuplicateFxRateSnapshot::forKey(
                $snapshot->source,
                $snapshot->baseCurrency,
                $snapshot->quoteCurrency,
                $snapshot->validFrom,
            );
        }

        $id = (int) (db()->insertID() ?: 0);

        if ($id > 0) {
            $snapshot->id = $id;
        }

        return $snapshot;
    }

    public function findLatest(string $base, string $quote, string $asOf): ?FxRateSnapshot
    {
        $row = db()->table('fx_rate_snapshots')
            ->where('base_currency', strtoupper($base))
            ->where('quote_currency', strtoupper($quote))
            ->where('valid_from <=', $asOf)
            ->orderBy('valid_from', 'DESC')
            ->orderBy('id', 'DESC')
            ->limit(1)
            ->get()
            ->getRowArray();

        return $row === null ? null : FxRateSnapshot::fromRow($row);
    }

    public function findByNaturalKey(string $source, string $base, string $quote, string $validFrom): ?FxRateSnapshot
    {
        $row = db()->table('fx_rate_snapshots')
            ->where('source', $source)
            ->where('base_currency', strtoupper($base))
            ->where('quote_currency', strtoupper($quote))
            ->where('valid_from', $validFrom)
            ->limit(1)
            ->get()
            ->getRowArray();

        return $row === null ? null : FxRateSnapshot::fromRow($row);
    }
}
