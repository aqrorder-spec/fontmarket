<?php

declare(strict_types=1);

namespace Modules\Checkout\Infrastructure\Models;

use CodeIgniter\Model;
use Modules\Checkout\Domain\Entities\CheckoutSession;

/**
 * CI4 persistence model for checkout_sessions (CHK-001..004).
 *
 * - $allowedFields EXACT column list (mass-assignment guard); the money
 *   and identity block exists for INSERT only — the sole post-insert
 *   update path is DatabaseCheckoutSessionRepository::updateStatus(),
 *   which writes exactly status (+ order_id/payment_attempt_ref at
 *   confirm). CHK-003 spirit is enforced at the repository/use-case
 *   layer, not by the schema alone.
 * - $returnType is the domain entity: CI4 4.7's DataConverter discovers
 *   CheckoutSession::reconstruct() and rehydrates from casted rows.
 * - useSoftDeletes = false: checkout history lives in the status machine
 *   (terminal states), never in a deleted_at flag.
 * - useTimestamps = true: created_at/updated_at are framework-managed;
 *   expires_at is set explicitly by InitiateCheckout.
 *
 * @covers CHK-001 CHK-002 CHK-003 CHK-004
 */
final class CheckoutSessionModel extends Model
{
    protected $table         = 'checkout_sessions';
    protected $primaryKey   = 'id';
    protected $returnType   = CheckoutSession::class;
    protected $useSoftDeletes = false;

    protected $useTimestamps = true;
    protected $dateFormat    = 'datetime';
    protected $createdField  = 'created_at';
    protected $updatedField  = 'updated_at';

    protected $protectFields = true;

    /**
     * @var list<string>
     */
    protected $allowedFields = [
        'session_ref',
        'buyer_id',
        'cart_snapshot',
        'currency',
        'subtotal_minor',
        'discount_minor',
        'fee_minor',
        'tax_minor',
        'total_minor',
        'status',
        'idempotency_key',
        'order_id',
        'payment_attempt_ref',
        'coupon_code',
        'expires_at',
    ];

    /**
     * Read-side casts; datetimes and the snapshot JSON stay raw strings so
     * the pure domain entity can parse them itself.
     *
     * @var array<string, string>
     */
    protected array $casts = [
        'buyer_id'       => 'integer',
        'subtotal_minor' => 'integer',
        'discount_minor' => 'integer',
        'fee_minor'      => 'integer',
        'tax_minor'      => 'integer',
        'total_minor'    => 'integer',
        'order_id'       => '?integer',
    ];
}
