<?php

declare(strict_types=1);

namespace Modules\Payment\Infrastructure\Models;

use CodeIgniter\Model;

/**
 * CI4 persistence model for refunds (PAY-007).
 *
 * - useSoftDeletes = false: refund rows are financial records —
 *   never removed; the trail lives in status + audit + outbox events.
 * - useTimestamps = true: created_at/updated_at framework-managed;
 *   processed_at is written explicitly on the processed transition.
 *
 * @covers PAY-007
 */
final class RefundModel extends Model
{
    protected $table         = 'refunds';
    protected $primaryKey    = 'id';
    protected $returnType    = 'array';
    protected $useSoftDeletes = false;

    protected $useTimestamps = true;
    protected $dateFormat    = 'datetime';
    protected $createdField  = 'created_at';
    protected $updatedField = 'updated_at';

    protected $protectFields = true;

    /** @var list<string> */
    protected $allowedFields = [
        'refund_ref',
        'payment_transaction_id',
        'order_id',
        'amount_minor',
        'currency',
        'provider',
        'reason',
        'status',
        'provider_refund_id',
        'actor_id',
        'processed_at',
        'first_provider_request_at',
        'retry_attempts',
        'last_attempt_at',
        'retry_lease_token',
        'retry_lease_expires_at',
    ];

    /**
     * Read-side casts; datetimes stay raw strings.
     *
     * @var array<string, string>
     */
    protected array $casts = [
        'payment_transaction_id' => 'integer',
        'order_id'               => 'integer',
        'amount_minor'           => 'integer',
        'actor_id'               => '?integer',
    ];
}
