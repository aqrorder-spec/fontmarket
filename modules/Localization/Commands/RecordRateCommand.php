<?php

declare(strict_types=1);

namespace Modules\Localization\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Common\Authorization\ActorContextFactory;
use Common\Authorization\AuthorizationDeniedException;
use Modules\Localization\Config\Services as LocalizationServices;

/**
 * Operator FX-rate ingestion (D06-BUILD-01; DEC-022): the admin-managed
 * immutable-snapshot surface —
 *
 *   spark localization:record-rate --base=USD --quote=IDR \
 *       --rate=15750.5 --from=2027-01-02 00:00:00 \
 *       [--until=2027-01-03 00:00:00] [--source=admin-bi-midrate] \
 *       --by=<operatorUserId>
 *
 * The payment-CLI actor recipe: the operator identity resolves from the
 * REAL RBAC directory (ActorContextFactory::forUserId — fail-closed,
 * never a self-asserted grant) and the gate is the module's operator
 * permission LOCALIZATION_FX_RATES_MANAGE. The rate is operator-entered
 * mid-rate (the documented reference: Bank Indonesia) — no external
 * API, no credential, ever.
 *
 * @covers LOC-001 DEC-022
 */
final class RecordRateCommand extends BaseCommand
{
    /** @var string */
    protected $group = 'localization';

    /** @var string */
    protected $name = 'localization:record-rate';

    /** @var string */
    protected $description = 'Record one FX-rate snapshot (operator action; audited; append-only).';

    /** @var list<string> */
    protected $usage = [
        'spark localization:record-rate --base=USD --quote=IDR --rate=15750.5 --from=2027-01-02 00:00:00 --by=<operatorUserId>',
    ];

    /** @var list<string> */
    protected $options = [
        '--base'    => 'Base currency (closed set IDR/USD per ADR-0024).',
        '--quote'   => 'Quote currency (must differ from base).',
        '--rate'    => 'Positive decimal, at most 10 fraction digits (exact scaled storage).',
        '--from'    => 'Effective window open (Y-m-d H:i:s).',
        '--until'   => 'Optional window close (Y-m-d H:i:s); omitted = until superseded.',
        '--source'  => 'Optional source label (default admin-bi-midrate — the DEC-022 documented reference).',
        '--by'      => 'Operator user id (REQUIRED — the audit record).',
    ];

    /**
     * @param array<string, mixed>|list<string> $params
     */
    public function run(array $params): int
    {
        $base   = strtoupper((string) (CLI::getOption('base') ?? ''));
        $quote  = strtoupper((string) (CLI::getOption('quote') ?? ''));
        $rate   = (string) (CLI::getOption('rate') ?? '');
        $from   = (string) (CLI::getOption('from') ?? '');
        $until  = (string) (CLI::getOption('until') ?? '');
        $source = (string) (CLI::getOption('source') ?? 'admin-bi-midrate');

        $missing = [];

        foreach (['base' => $base, 'quote' => $quote, 'rate' => $rate, 'from' => $from] as $name => $value) {
            if ($value === '') {
                $missing[] = $name;
            }
        }

        if ($missing !== []) {
            CLI::error('Missing required options: ' . implode(', ', $missing) . '.');

            return 1;
        }

        $operatorId = (int) (CLI::getOption('by') ?? 0);

        if ($operatorId <= 0) {
            CLI::error('The rate record requires --by=<operatorUserId> (the operator identity is the audit record).');

            return 1;
        }

        $actor = ActorContextFactory::forUserId($operatorId);

        if ($actor === null) {
            CLI::error(sprintf('User id %d resolves to no principal — the rate record fails closed.', $operatorId));

            return 1;
        }

        try {
            $snapshot = LocalizationServices::recordFxRateSnapshot()->handle(
                $actor,
                $source,
                $base,
                $quote,
                $rate,
                $from,
                $until === '' ? null : $until,
            );
        } catch (AuthorizationDeniedException $refused) {
            CLI::error('Authorization denied: ' . $refused->getMessage() . ' (localization.fx-rates.manage required).');

            return 1;
        } catch (\Throwable $refused) {
            CLI::error('The snapshot was refused: ' . $refused->getMessage());

            return 1;
        }

        CLI::write(sprintf(
            'FX snapshot #%d recorded: %s %s/%s (scaled %d) effective %s%s — audited + outboxed.',
            (int) ($snapshot->id ?? 0),
            $snapshot->source,
            $snapshot->baseCurrency,
            $snapshot->quoteCurrency,
            $snapshot->rateScaled,
            $snapshot->validFrom,
            $snapshot->validUntil === null ? ' (until superseded)' : ' until ' . $snapshot->validUntil,
        ));

        return 0;
    }
}
