<?php

declare(strict_types=1);

namespace Modules\Creator\Infrastructure\Models;

use CodeIgniter\Model;

/**
 * CI4 model for creator_payout_profiles (CRT-005).
 *
 * The encrypted-at-rest columns (account_holder_enc, account_number_enc,
 * routing_code_enc) are written ONLY by CreatorPayoutProfileRepository,
 * which encrypts values with service('encrypter'). Nothing else may
 * select or write these columns.
 *
 * $allowedFields exhaustive; soft deletes OFF (payout history must stay
 * reconstructable; PRD §10.6).
 *
 * @covers CRT-005
 */
final class CreatorPayoutProfilesModel extends Model
{
    protected $table            = 'creator_payout_profiles';
    protected $primaryKey       = 'id';
    // Entity auto-hydration is deliberately NOT bound here: raw rows carry
    // ciphertext columns (account_holder_enc, ...) whose keys do not match
    // the plaintext entity fields. The ONLY correct read path decrypts
    // inside CreatorPayoutProfileRepository; binding $returnType to the
    // entity would hydrate ciphertext into a plaintext-typed entity.
    protected $returnType       = 'array';
    protected $useSoftDeletes   = false;
    protected $useTimestamps    = true;
    protected $dateFormat        = 'datetime';
    protected $useAutoIncrement = true;

    /**
     * Sensitive columns in *_enc ciphertext form only. payout_method is a
     * generic channel label (values TBD DEC-011), not an account secret.
     */
    protected $allowedFields = [
        'user_id',
        'payout_method',
        'account_holder_enc',
        'account_number_enc',
        'routing_code_enc',
    ];

    /**
     * @var array<string, string> entity hydration casts for find() paths
     */
    protected array $casts = [
        'id'      => 'int',
        'user_id' => 'int',
    ];
}
