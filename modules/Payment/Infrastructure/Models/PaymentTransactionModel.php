<?php

declare(strict_types=1);

namespace Modules\Payment\Infrastructure\Models;

use CodeIgniter\Model;

/**
 * CI4 persistence model for payment_transactions (PAY-003/PAY-004).
 *
 * Insert-only child: useTimestamps=false (created_at is written
 * explicitly by the repository from the Clock), no updated_at, no soft
 * deletes. Status transitions (pending -> verified|failed) run through
 * repository updateStatus methods with the machine guarded in the
 * application commands — money columns never change after insert.
 *
 * @covers PAY-003 PAY-004
 */
final class PaymentTransactionModel extends Model
{
    protected $table         = 'payment_transactions';
    protected $primaryKey    = 'id';
    protected $returnType    = 'array';
    protected $useSoftDeletes = false;

    protected $useTimestamps = false;

    protected $protectFields = true;

    /** @var list<string> */
    protected $allowedFields = [
        'attempt_id',
        'provider',
        'provider_txn_id',
        'provider_event_id',
        'order_id',
        'amount_minor',
        'currency',
        'status',
        'verified_at',
        'created_at',
    ];

    /**
     * Read-side casts; datetimes stay raw strings.
     *
     * @var array<string, string>
     */
    protected array $casts = [
        'attempt_id'   => 'integer',
        'order_id'     => 'integer',
        'amount_minor' => 'integer',
    ];
}
