<?php

declare(strict_types=1);

namespace Modules\Payment\Infrastructure\Models;

use CodeIgniter\Model;

/**
 * CI4 persistence model for payment_late_recoveries (F-02, financial
 * P0 wave).
 *
 * - $allowedFields exhaustive (mass-assignment guard).
 * - useSoftDeletes = false: recovery cases are operational records.
 * - useTimestamps = true: created_at/updated_at framework-managed.
 *
 * @covers F-02
 */
final class PaymentLateRecoveryModel extends Model
{
    protected $table          = 'payment_late_recoveries';
    protected $primaryKey     = 'id';
    protected $returnType     = 'array';
    protected $useSoftDeletes = false;

    protected $useTimestamps = true;
    protected $dateFormat    = 'datetime';
    protected $createdField  = 'created_at';
    protected $updatedField = 'updated_at';

    protected $protectFields = true;

    /** @var list<string> */
    protected $allowedFields = [
        'order_id',
        'attempt_id',
        'provider',
        'provider_txn_id',
        'amount_minor',
        'currency',
        'status',
        'resolution_note',
        'resolved_by',
        'detected_at',
        'resolved_at',
    ];

    /** @var array<string, string> read-side casts; datetimes stay raw strings */
    protected array $casts = [
        'order_id'     => 'integer',
        'attempt_id'   => 'integer',
        'amount_minor' => 'integer',
    ];
}
