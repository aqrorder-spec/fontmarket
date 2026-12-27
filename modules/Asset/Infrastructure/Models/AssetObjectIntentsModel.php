<?php

declare(strict_types=1);

namespace Modules\Asset\Infrastructure\Models;

use CodeIgniter\Model;
use Modules\Asset\Domain\Entities\ObjectIntent;

/**
 * CI4 persistence model for asset_object_intents (S3-M12). Evidence
 * rows: useSoftDeletes = false; useTimestamps = false (the repository
 * stamps created_at/updated_at explicitly).
 *
 * @covers S3-M12
 */
final class AssetObjectIntentsModel extends Model
{
    protected $table         = 'asset_object_intents';
    protected $primaryKey    = 'id';
    protected $returnType     = ObjectIntent::class;
    protected $useSoftDeletes = false;

    protected $useTimestamps = false;

    protected $protectFields = true;

    /** @var list<string> */
    protected $allowedFields = [
        'intent_kind',
        'object_key',
        'expected_version_id',
        'state',
        'attempts',
        'last_error',
        'next_attempt_at',
        'created_at',
        'updated_at',
    ];

    /**
     * @var array<string, string>
     */
    protected array $casts = [
        'attempts'            => 'integer',
        // '?integer': the parent reference is NULLABLE — the CI4 strict
        // DataCaster otherwise refuses a null value on insert (the
        // S3-M12 CI-feedback round 1 exposure: the nullable-intent
        // inserts died as swallowed InvalidArgumentExceptions).
        'expected_version_id' => '?integer',
    ];
}
