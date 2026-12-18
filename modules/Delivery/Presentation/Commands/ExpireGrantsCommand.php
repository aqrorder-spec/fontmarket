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

        $events = DeliveryServices::downloadEventRepository();

        foreach ($grants as $grant) {
            DeliveryServices::downloadGrantRepository()->markExpired((int) $grant->id, $now);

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
        }

        CLI::write(sprintf('Expired %d download grant(s).', count($grants)), 'green');
    }
}
