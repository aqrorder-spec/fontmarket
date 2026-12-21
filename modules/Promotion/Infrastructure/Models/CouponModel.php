<?php

declare(strict_types=1);

namespace Modules\Promotion\Infrastructure\Models;

use CodeIgniter\Model;
use Modules\Promotion\Domain\Entities\Coupon;

/**
 * CI4 persistence model for `coupons` (PRD §6.10; MKT-001).
 *
 * Conventions (sibling models): $returnType binds the domain entity
 * through the DataConverter reconstruct() seam; $allowedFields is the
 * EXACT write surface (mass-assignment guard); bool is_active uses the
 * int-bool cast rule (raw driver values stay integers on MySQL/SQLite,
 * MEMORY int-bool-cast rule); DATETIME timestamps come back as strings.
 *
 * @covers MKT-001
 */
final class CouponModel extends Model
{
    protected $table         = 'coupons';
    protected $primaryKey    = 'id';
    protected $returnType    = Coupon::class;
    protected $useSoftDeletes = false;

    /** @var list<string> */
    protected $allowedFields = [
        'code',
        'discount_type',
        'discount_value',
        'usage_limit_global',
        'usage_limit_per_user',
        'min_cart_amount_minor',
        'eligible_license_templates',
        'starts_at',
        'ends_at',
        'is_active',
    ];

    protected $useTimestamps = true;
    protected $dateFormat    = 'datetime';

    /**
     * Read-side casts (also the DataConverter gate: with casts declared,
     * model find() hydrates through the reconstruct() seam instead of the
     * Result fetchObject path — same posture as every sibling entity
     * model). Nullable ints for the optional rule columns; int-bool for
     * is_active (raw driver ints, MEMORY int-bool-cast rule).
     *
     * @var array<string, string>
     */
    protected array $casts = [
        'discount_value' => 'integer',
        'usage_limit_global' => '?integer',
        'usage_limit_per_user' => '?integer',
        'min_cart_amount_minor' => '?integer',
        'is_active' => 'int-bool',
    ];
}
