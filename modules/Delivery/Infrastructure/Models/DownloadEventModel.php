<?php

declare(strict_types=1);

namespace Modules\Delivery\Infrastructure\Models;

use CodeIgniter\Model;

/**
 * download_events table model (STR-009; PRD §10.3).
 *
 * Append-only: no updated_at column exists, so useTimestamps stays OFF
 * and the repository stamps created_at manually from the injected Clock
 * (determinism in tests).
 *
 * @covers STR-009
 */
final class DownloadEventModel extends Model
{
    protected $table      = 'download_events';
    protected $primaryKey = 'id';

    /** @var list<string> */
    protected $allowedFields = [
        'grant_id',
        'entitlement_id',
        'buyer_id',
        'asset_version_id',
        'result',
        'reason',
        'correlation_id',
        'created_at',
    ];

    protected $useTimestamps = false;
    protected $dateFormat    = 'datetime';
}
