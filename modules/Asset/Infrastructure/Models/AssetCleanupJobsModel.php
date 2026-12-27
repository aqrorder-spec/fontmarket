<?php

declare(strict_types=1);

namespace Modules\Asset\Infrastructure\Models;

use CodeIgniter\Model;
use Modules\Asset\Domain\Entities\AssetCleanupJob;

/**
 * CI4 persistence model for asset_cleanup_jobs (S3-M09). Evidence
 * rows: useSoftDeletes = false; useTimestamps = false (the repository
 * stamps created_at/updated_at explicitly).
 *
 * @covers S3-M09
 */
final class AssetCleanupJobsModel extends Model
{
    protected $table         = 'asset_cleanup_jobs';
    protected $primaryKey    = 'id';
    protected $returnType     = AssetCleanupJob::class;
    protected $useSoftDeletes = false;

    protected $useTimestamps = false;

    protected $protectFields = true;

    /** @var list<string> */
    protected $allowedFields = [
        'job_kind',
        'object_key',
        'status',
        'attempts',
        'last_error',
        'next_attempt_at',
        'created_at',
        'updated_at',
    ];

    /** @var array<string, string> */
    protected array $casts = [
        'attempts' => 'integer',
    ];
}
