<?php

declare(strict_types=1);

namespace Modules\Identity\Infrastructure\Models;

use CodeIgniter\Model;
use Modules\Identity\Domain\Entities\UserProfile;

/**
 * CI4 model for Identity-owned `user_profiles` (PRD §10.1).
 *
 * $allowedFields is EXHAUSTIVE for the table's writable columns (CONVENTIONS:
 * mass-assignment allowlist — PRD §14.1 L3); created_at/updated_at are
 * managed by the model timestamps, not $allowedFields. No soft deletes:
 * profile rows die with their user (FK ON DELETE CASCADE).
 *
 * @covers PRD AUTH-001 (profile storage for registered users)
 */
final class UserProfileModel extends Model
{
    protected $table         = 'user_profiles';
    protected $primaryKey    = 'id';
    protected $returnType    = UserProfile::class;
    protected $useSoftDeletes = false;
    protected $useTimestamps = true;
    protected $dateFormat    = 'datetime';
    protected $useAutoIncrement = true;

    /** @var list<string> */
    protected $allowedFields = [
        'user_id',
        'display_name',
        'email_verified_at',
    ];
}
