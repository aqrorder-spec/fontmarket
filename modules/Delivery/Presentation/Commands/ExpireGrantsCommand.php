<?php

declare(strict_types=1);

namespace Modules\Delivery\Presentation\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Modules\Delivery\Config\Services as DeliveryServices;
use Modules\Delivery\Domain\Entities\DownloadEvent;

/**
 * Expire stale download grants (STR-008 short-TTL hygiene; STR-009
 * recorded expirations): issued grants whose TTL elapsed are moved
 * issued -> expired (TransitionGuard-guarded) with an event row each.
 *
 * Intended schedule: EVERY 5 MINUTES via app/Config/Tasks.php — PRD
 * §6.8 presigned-URL hygiene (expired grants stop being redeemable even
 * lazily). This module deliberately does NOT touch app/Config/Tasks.php
 * (out of its write scope): the scheduler owner wires
 * `php spark delivery:expire-grants` into the runner (PRD §16 task
 * table's TTL hygiene row). The lazy expiry inside RedeemGrant covers
 * grants that are attempted after expiry regardless of the sweep.
 *
 * @covers STR-008 STR-009
 */
final class ExpireGrantsCommand extends BaseCommand
{
    protected $group       = 'delivery';
    protected $name       = 'delivery:expire-grants';
    protected $description = 'Expires issued download grants whose short TTL elapsed.';

    protected $usage = 'delivery:expire-grants [limit]';

    protected $arguments = [
        'limit' => 'Maximum grants to sweep in one run (default 100, capped at 1000).',
    ];

    public function run(array $params): void
    {
        $limit = (int) ($params[0] ?? 100);

        if ($limit < 1) {
            $limit = 100;
        }

        $limit = min($limit, 1000);

        $now    = service('clock')->now();
        $grants = DeliveryServices::downloadGrantRepository()->listExpired($now, $limit);

        $events  = DeliveryServices::downloadEventRepository();
        $expired = 0;

        foreach ($grants as $grant) {
            // PM2-DEL-01 (2026-12-28): the expired event is appended ONLY
            // on markExpired's TRUE verdict — a redemption landing between
            // the selection and this write moves the row off 'issued'
            // first, and the row state is authoritative: the event log
            // must not over-record an expired/ttl_swept event for a
            // grant that was actually redeemed (the conditional write
            // held; only the log was lying before this fix).
            if (! DeliveryServices::downloadGrantRepository()->markExpired((int) $grant->id, $now)) {
                log_message(
                    'info',
                    '[delivery] grant #{id} raced past issued before the sweep write; no expired event recorded.',
                    ['id' => $grant->id],
                );

                continue;
            }

            // Swept expiry: correlation is null (CLI context, no request).
            $events->append(DownloadEvent::record(
                $grant->id,
                $grant->entitlementId,
                $grant->buyerId,
                $grant->assetVersionId,
                DownloadEvent::RESULT_EXPIRED,
                'ttl_swept',
                null,
            ));

            $expired++;
        }

        CLI::write(sprintf('Expired %d download grant(s).', $expired), 'green');
    }
}
