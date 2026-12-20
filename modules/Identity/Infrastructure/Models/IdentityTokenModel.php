<?php

declare(strict_types=1);

namespace Modules\Identity\Infrastructure\Models;

use CodeIgniter\Model;
use Modules\Identity\Domain\Entities\IdentityToken;

/**
 * CI4 model for Identity-owned `identity_tokens` (AUTH-002).
 *
 * $allowedFields is EXHAUSTIVE for the writable columns (CONVENTIONS:
 * mass-assignment allowlist — PRD §14.1 L3); created_at/updated_at are
 * managed by the model timestamps, not $allowedFields. No soft deletes.
 *
 * @covers PRD AUTH-002 (hashed token storage)
 */
final class IdentityTokenModel extends Model
{
    protected $table           = 'identity_tokens';
    protected $primaryKey      = 'id';
    protected $returnType      = IdentityToken::class;
    protected $useSoftDeletes   = false;
    protected $useTimestamps   = true;
    protected $dateFormat      = 'datetime';
    protected $useAutoIncrement = true;

    /** @var list<string> */
    protected $allowedFields = [
        'user_id',
        'purpose',
        'token_hash',
        'expires_at',
        'consumed_at',
    ];
}
