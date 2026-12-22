<?php

declare(strict_types=1);

namespace Modules\Payment\Infrastructure\Models;

use CodeIgniter\Model;

/**
 * CI4 persistence model for payment_attempts (PAY-001/PAY-002).
 *
 * - $allowedFields exhaustive (mass-assignment guard); money and
 *   identity columns are INSERT-only — the sole post-insert update path
 *   is DatabasePaymentAttemptRepository::updateStatus (status column).
 * - useSoftDeletes = false: payment rows are financial records, never
 *   soft-deleted.
 * - useTimestamps = true: created_at/updated_at framework-managed;
 *   expires_at is written explicitly by the repository.
 *
 * @covers PAY-001 PAY-002
 */
final class PaymentAttemptModel extends Model
{
    protected $table         = 'payment_attempts';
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
        'attempt_ref',
        'order_id',
        'provider',
        'provider_reference',
        'amount_minor',
        'currency',
        'status',
        'redirect_url',
        'return_url',
        'cancel_url',
        'idempotency_key',
        'expires_at',
    ];

    /**
     * Read-side casts; datetimes stay raw strings.
     *
     * @var array<string, string>
     */
    protected array $casts = [
        'order_id'     => 'integer',
        'amount_minor' => 'integer',
    ];
}
