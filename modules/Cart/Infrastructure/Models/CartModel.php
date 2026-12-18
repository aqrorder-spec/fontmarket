<?php

declare(strict_types=1);

namespace Modules\Cart\Infrastructure\Models;

use CodeIgniter\Model;
use Modules\Cart\Domain\Entities\Cart;

/**
 * CI4 persistence model for carts (CHK-001; one row per user, currency
 * resolved from the first item — no price columns, CHK-002).
 *
 * - $allowedFields exhaustive (mass-assignment guard, PRD §14.1 L3); id is
 *   AI; timestamps are framework-managed.
 * - $returnType is the domain entity: CI4 4.7's DataConverter discovers
 *   Cart::reconstruct() and rehydrates from casted rows; repositories also
 *   map raw query-builder rows via Cart::fromRow().
 * - useSoftDeletes = false: expiry is the TTL batch cleanup (CHK-006), not
 *   a deleted_at flag.
 *
 * @covers CHK-001 CHK-002
 */
final class CartModel extends Model
{
    protected $table         = 'carts';
    protected $primaryKey    = 'id';
    protected $returnType    = Cart::class;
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
        'user_id',
        'currency',
    ];

    /**
     * Read-side casts; datetimes stay raw strings so the pure domain entity
     * can parse them itself.
     *
     * @var array<string, string>
     */
    protected array $casts = [
        'user_id' => 'integer',
    ];
}
