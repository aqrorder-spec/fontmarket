<?php

declare(strict_types=1);

namespace Modules\Creator\Infrastructure\Models;

use CodeIgniter\Model;
use Modules\Creator\Domain\Entities\CreatorApplication;

/**
 * CI4 model for creator_applications (CRT-001).
 *
 * $allowedFields is exhaustive (mass-assignment guard, PRD §14.1 L3);
 * $returnType hydrates the domain entity via CreatorApplication::reconstruct();
 * useSoftDeletes stays OFF — application/decision history is never
 * soft-deleted (PRD §10.6: soft delete must not erase history).
 *
 * @covers CRT-001
 */
final class CreatorApplicationsModel extends Model
{
    protected $table            = 'creator_applications';
    protected $primaryKey       = 'id';
    protected $returnType       = CreatorApplication::class;
    protected $useSoftDeletes   = false;
    protected $useTimestamps    = true;
    protected $dateFormat        = 'datetime';
    protected $useAutoIncrement = true;

    /** Sensitive columns never selected outside repository projections. */
    protected $allowedFields = [
        'user_id',
        'display_name',
        'portfolio_url',
        'motivation',
        'status',
        'submitted_at',
        'decided_by',
        'decided_at',
        'decision_note',
    ];

    /**
     * @var array<string, string> entity hydration casts for find() paths
     */
    protected array $casts = [
        'id'         => 'int',
        'user_id'    => 'int',
        'decided_by' => '?int',
    ];
}
