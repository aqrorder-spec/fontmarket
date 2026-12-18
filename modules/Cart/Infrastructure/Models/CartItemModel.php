<?php

declare(strict_types=1);

namespace Modules\Cart\Infrastructure\Models;

use CodeIgniter\Model;
use Modules\Cart\Domain\Entities\CartItem;

/**
 * CI4 persistence model for cart_items (CHK-003): one row per
 * (cart, product, license option) triple with a quantity — identifiers and
 * quantity only, deliberately price-free (CHK-002: the browser price is
 * never stored or trusted).
 *
 * - $allowedFields exhaustive (mass-assignment guard, PRD §14.1 L3);
 *   timestamps are framework-managed on insert, and refreshed by the
 *   repository's builder updates (builder writes bypass model events).
 * - $returnType is the domain entity (CI4 4.7 DataConverter reconstruct()
 *   seam); repositories also map raw query-builder rows via
 *   CartItem::fromRow().
 * - useSoftDeletes = false: item removal is a physical delete (no history
 *   requirement on the cart).
 *
 * @covers CHK-002 CHK-003
 */
final class CartItemModel extends Model
{
    protected $table         = 'cart_items';
    protected $primaryKey    = 'id';
    protected $returnType    = CartItem::class;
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
        'cart_id',
        'product_id',
        'license_option_id',
        'quantity',
    ];

    /**
     * Read-side casts; datetimes stay raw strings so the pure domain entity
     * can parse them itself.
     *
     * @var array<string, string>
     */
    protected array $casts = [
        'cart_id'            => 'integer',
        'product_id'         => 'integer',
        'license_option_id'  => 'integer',
        'quantity'           => 'integer',
    ];
}
