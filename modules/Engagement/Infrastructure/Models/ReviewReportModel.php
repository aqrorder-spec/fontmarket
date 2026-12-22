<?php

declare(strict_types=1);

namespace Modules\Engagement\Infrastructure\Models;

use CodeIgniter\Model;
use Modules\Engagement\Domain\Entities\ReviewReport;

/**
 * CI4 persistence model for `review_reports` (PRD §6.11; ENG-003) —
 * one report per (review, reporter) via the UNIQUE constraint; reads
 * hydrate the entity through the DataConverter reconstruct() seam.
 * Resolved reports are immutable history (moderation columns written
 * only through the resolution path).
 *
 * @covers ENG-003
 */
final class ReviewReportModel extends Model
{
    protected $table         = 'review_reports';
    protected $primaryKey    = 'id';
    protected $returnType    = ReviewReport::class;
    protected $useSoftDeletes = false;

    /** @var list<string> */
    protected $allowedFields = [
        'review_id',
        'reporter_id',
        'reason',
        'details',
        'status',
        'moderated_by',
        'moderation_reason',
        'moderated_at',
    ];

    protected $useTimestamps = true;
    protected $dateFormat    = 'datetime';

    /**
     * Read-side casts (DataConverter gate — the reconstruct() seam only
     * engages when casts are declared; CouponModel note applies).
     *
     * @var array<string, string>
     */
    protected array $casts = [
        'review_id'   => 'integer',
        'reporter_id' => 'integer',
        'moderated_by' => '?integer',
    ];
}
