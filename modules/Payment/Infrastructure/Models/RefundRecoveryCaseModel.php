<?php

declare(strict_types=1);

namespace Modules\Payment\Infrastructure\Models;

use CodeIgniter\Model;

/**
 * CI4 persistence model for refund recovery cases (P1-RF-02 follow-up —
 * retry & recovery).
 *
 * - useSoftDeletes = false: recovery cases are operational records —
 *   never removed; resolution is a one-way status mutation.
 * - useTimestamps = true: created_at/updated_at framework-managed;
 *   resolved_at is written explicitly on the resolution mutation.
 *
 * @covers PAY-007 P1-RF-02
 */
final class RefundRecoveryCaseModel extends Model
{
    protected $table         = 'refund_recovery_cases';
    protected $primaryKey    = 'id';
    protected $returnType    = 'array';
    protected $useSoftDeletes = false;

    protected $useTimestamps = true;
    protected $dateFormat    = 'datetime';
    protected $createdField  = 'created_at';
    protected $updatedField  = 'updated_at';

    protected $protectFields = true;

    /** @var list<string> */
    protected $allowedFields = [
        'refund_id',
        'refund_ref',
        'payment_transaction_id',
        'order_id',
        'provider',
        'provider_capture_id',
        'amount_minor',
        'currency',
        'reason_code',
        'status',
        'resolution',
        'evidence_ref',
        'resolved_by',
        'resolved_at',
    ];

    /**
     * Read-side casts; datetimes stay raw strings.
     *
     * @var array<string, string>
     */
    protected array $casts = [
        'refund_id'              => 'integer',
        'payment_transaction_id' => 'integer',
        'order_id'               => 'integer',
        'amount_minor'           => 'integer',
        'resolved_by'            => '?integer',
    ];
}
