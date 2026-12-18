<?php

declare(strict_types=1);

namespace Modules\Finance\Presentation\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Modules\Finance\Config\Services as FinanceServices;

/**
 * spark finance:reconcile-payouts [limit] (FIN-006, SHOULD):
 * walks 'sent' payout transactions past the reconcile window and closes
 * the book-vs-provider comparison (fake provider observation, DEC-006/011
 * — matched by construction until a real provider adapter lands).
 *
 * NOT registered in app/Config/Tasks.php by design (the task scheduler
 * registration is a wave-6 Admin decision).
 *
 * @covers FIN-006
 */
final class ReconcilePayoutsCommand extends BaseCommand
{
    public const GROUP       = 'Finance';
    public const NAME        = 'finance:reconcile-payouts';
    public const DESCRIPTION = 'Reconciles sent payout transfers against the (fake) provider report.';

    public function run(array $params)
    {
        $limit = (int) ($params[0] ?? \Modules\Finance\Config\FinanceRules::RECONCILE_BATCH_LIMIT);

        $count = FinanceServices::reconcilePayouts()->handle($limit);

        CLI::write(sprintf('Reconciled %d sent payout transfer(s).', $count), $count > 0 ? 'green' : 'yellow');

        if ($count === 0) {
            CLI::write('Nothing to reconcile: no sent transfers older than the window, or all already reconciled.', 'yellow');
        }

        return EXIT_SUCCESS;
    }
}
