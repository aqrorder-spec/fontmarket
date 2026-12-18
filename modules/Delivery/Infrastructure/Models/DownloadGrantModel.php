<?php

declare(strict_types=1);

namespace Modules\Delivery\Infrastructure\Models;

use CodeIgniter\Model;

/**
 * download_grants table model (STR-008; PRD §10.3).
 *
 * allowedFields is the exact insert/update column set; timestamps are
 * clock-stamped by the repository (CI4 fills created_at/updated_at only
 * when the row does not already carry them, so the injected Clock stays
 * authoritative — determinism in tests).
 *
 * @covers STR-008
 */
final class DownloadGrantModel extends Model
{
    protected $table      = 'download_grants';
    protected $primaryKey = 'id';

    /** @var list<string> */
    protected $allowedFields = [
        'grant_ref',
        'entitlement_id',
        'buyer_id',
        'asset_version_id',
        'object_key',
        'delivery_mode',
        'url',
        'status',
        'attempts',
        'expires_at',
        'created_at',
        'updated_at',
    ];

    protected $useTimestamps = true;
    protected $dateFormat    = 'datetime';
}
