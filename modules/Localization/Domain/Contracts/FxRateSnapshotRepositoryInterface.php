<?php

declare(strict_types=1);

namespace Modules\Localization\Domain\Contracts;

use Modules\Localization\Domain\Entities\FxRateSnapshot;

/**
 * The append-only FX snapshot store (LOC-001).
 *
 * add() is INSERT-only and classifies the natural-key collision on both
 * CI4 shapes into the typed DuplicateFxRateSnapshot (the CRE-01/A7
 * recipe). findLatest() is the resolver's read: the freshest row for the
 * pair whose valid_from is at or before $asOf — window semantics are the
 * caller's (ResolveFxRate).
 */
interface FxRateSnapshotRepositoryInterface
{
    /**
     * @throws \Modules\Localization\Domain\Exceptions\DuplicateFxRateSnapshot
     */
    public function add(FxRateSnapshot $snapshot): FxRateSnapshot;

    /**
     * The freshest row for the pair with valid_from <= $asOf (the window
     * verdict itself is the query's caller's — the row may be stale).
     */
    public function findLatest(string $base, string $quote, string $asOf): ?FxRateSnapshot;

    /**
     * The natural-key re-read (the duplicate classification's own
     * verification — the A7 re-read discipline).
     */
    public function findByNaturalKey(string $source, string $base, string $quote, string $validFrom): ?FxRateSnapshot;
}
