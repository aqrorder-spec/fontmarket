<?php

declare(strict_types=1);

namespace Modules\Engagement\Infrastructure\Models;

use CodeIgniter\Model;
use Modules\Engagement\Domain\Entities\Review;

/**
 * CI4 persistence model for `reviews` (PRD §6.11; ENG-001).
 *
 * Conventions (sibling models): $returnType binds the domain entity
 * through the DataConverter reconstruct() seam; $allowedFields is the
 * EXACT write surface (mass-assignment guard). `deleted_at` is a PLAIN
 * nullable column (NOT CI4 useSoftDeletes): public queries filter it
 * explicitly, the moderation queue decides its own visibility, and the
 * soft-deleted row stays queryable as moderation evidence (ADR-0026
 * §5). Moderation columns (reason/actor/timestamp) are written only
 * through the moderation transition path.
 *
 * @covers ENG-001
 */
final class ReviewModel extends Model
{
    protected $table         = 'reviews';
    protected $primaryKey    = 'id';
    protected $returnType    = Review::class;
    protected $useSoftDeletes = false;

    /** @var list<string> */
    protected $allowedFields = [
        'product_id',
        'buyer_id',
        'rating',
        'title',
        'body',
        'status',
        'moderation_reason',
        'moderated_by',
        'moderated_at',
        'deleted_at',
    ];

    protected $useTimestamps = true;
    protected $dateFormat    = 'datetime';

    /**
     * Read-side casts (also the DataConverter gate: with casts declared,
     * model find() hydrates through the reconstruct() seam — CouponModel
     * note applies).
     *
     * @var array<string, string>
     */
    protected array $casts = [
        'product_id'     => 'integer',
        'buyer_id'       => 'integer',
        'rating'         => 'integer',
        'moderated_by'   => '?integer',
    ];
}
