<?php

declare(strict_types=1);

namespace Modules\Finance\Presentation\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use DateTimeImmutable;
use Modules\Finance\Config\Services as FinanceServices;

/**
 * spark finance:generate-statement {creatorId} {Y-m-d} {Y-m-d} (FIN-003):
 * generates the creator statement for [start, end] from the append-only
 * ledger (idempotent per creator/period/currency — re-runs return the
 * existing statement id).
 *
 * @covers FIN-003
 */
final class GenerateStatementCommand extends BaseCommand
{
    public const GROUP       = 'Finance';
    public const NAME        = 'finance:generate-statement';
    public const DESCRIPTION = 'Generates a creator statement for a period (creatorId, start Y-m-d, end Y-m-d).';

    /** @var array<string, mixed> usage/help */
    protected $arguments = [
        'creatorId' => 'Creator user id',
        'start'     => 'Period start date (Y-m-d)',
        'end'       => 'Period end date (Y-m-d)',
    ];

    public function run(array $params)
    {
        $creatorId = (int) ($params[0] ?? 0);
        $start     = (string) ($params[1] ?? '');
        $end       = (string) ($params[2] ?? '');

        if ($creatorId <= 0 || $start === '' || $end === '') {
            CLI::error('Usage: php spark finance:generate-statement {creatorId} {Y-m-d} {Y-m-d}');

            return EXIT_ERROR;
        }

        try {
            $periodStart = new DateTimeImmutable($start . ' 00:00:00', new \DateTimeZone('UTC'));
            $periodEnd   = new DateTimeImmutable($end . ' 23:59:59', new \DateTimeZone('UTC'));
        } catch (\Exception) {
            CLI::error('Dates must be valid Y-m-d values.');

            return EXIT_ERROR;
        }

        $statementId = FinanceServices::generateCreatorStatement()->handle($creatorId, $periodStart, $periodEnd);

        if ($statementId === 0) {
            CLI::write(sprintf('Creator #%d had no ledger activity in %s..%s (nothing generated).', $creatorId, $start, $end), 'yellow');

            return EXIT_SUCCESS;
        }

        CLI::write(sprintf('Creator #%d statement for %s..%s recorded as statement #%d.', $creatorId, $start, $end, $statementId), 'green');

        return EXIT_SUCCESS;
    }
}
