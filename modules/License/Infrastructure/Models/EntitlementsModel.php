<?php

declare(strict_types=1);

namespace Modules\License\Infrastructure\Models;

use CodeIgniter\Model;
use Modules\License\Domain\Entities\Entitlement;

/**
 * CI4 persistence model for entitlements (LIC-003..LIC-005).
 *
 * - $allowedFields exhaustive (PRD §14.1 L3 mass-assignment guard); id and
 *   timestamps are framework-managed.
 * - useSoftDeletes = false: entitlement rows and their status-change
 *   history are NEVER removed (LIC-005 — audit_logs + the outbox event
 *   carry the trail; the row itself only flips status).
 * - The model is also the base table for the cross-module JOIN reads in
 *   EntitlementQuery / LicenseReceiptQuery (explicit projections).
 *
 * @covers LIC-003 LIC-004 LIC-005
 */
final class EntitlementsModel extends Model
{
    protected $table         = 'entitlements';
    protected $primaryKey    = 'id';
    protected $returnType    = Entitlement::class;
    protected $useSoftDeletes = false;

    protected $useTimestamps = true;
    protected $dateFormat    = 'datetime';
    protected $createdField  = 'created_at';
    protected $updatedField = 'updated_at';

    protected $protectFields = true;

    /** @var list<string> */
    protected $allowedFields = [
        'buyer_id',
        'order_id',
        'order_item_id',
        'product_id',
        'asset_version_id',
        'license_snapshot_id',
        'status',
        'status_reason',
        'status_changed_at',
    ];

    /**
     * Read-side casts: nullable identity pointers as integers; status is a
     * plain string (machine validation lives in TransitionGuard — schema
     * stays CHECK-free).
     *
     * @var array<string, string>
     */
    protected array $casts = [
        'buyer_id'            => '?integer',
        'order_id'            => '?integer',
        'order_item_id'      => '?integer',
        'product_id'         => '?integer',
        'asset_version_id'   => '?integer',
        'license_snapshot_id' => '?integer',
    ];
}
