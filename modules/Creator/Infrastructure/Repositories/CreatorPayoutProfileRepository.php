<?php

declare(strict_types=1);

namespace Modules\Creator\Infrastructure\Repositories;

use CodeIgniter\Encryption\EncrypterInterface;
use Modules\Creator\Domain\Contracts\CreatorPayoutProfileRepositoryInterface;
use Modules\Creator\Domain\Entities\CreatorPayoutProfile;
use Modules\Creator\Infrastructure\Models\CreatorPayoutProfilesModel;
use RuntimeException;

/**
 * CI4 implementation of the creator payout profile repository (CRT-005).
 *
 * THE ONLY place where sensitive payout fields are encrypted/decrypted:
 * service('encrypter') (CI4 Encryption, key from environment — never
 * hardcoded). Ciphertext is base64-wrapped because the CI4 default
 * OpenSSLHandler returns raw binary; the *_enc columns are TEXT.
 *
 * Decrypted values exist only in the in-memory entity returned by reads.
 * Nothing here logs values; audit context is produced by the use case
 * (field names only).
 *
 * @covers CRT-005
 */
final class CreatorPayoutProfileRepository implements CreatorPayoutProfileRepositoryInterface
{
    private const SELECT_COLUMNS = 'id, user_id, payout_method, account_holder_enc, account_number_enc, routing_code_enc, created_at, updated_at';

    private readonly CreatorPayoutProfilesModel $model;

    private ?EncrypterInterface $encrypter;

    public function __construct(?EncrypterInterface $encrypter = null)
    {
        $this->model     = new CreatorPayoutProfilesModel();
        $this->encrypter = $encrypter;
    }

    public function save(CreatorPayoutProfile $profile): CreatorPayoutProfile
    {
        $existing = db()->table('creator_payout_profiles')
            ->select('id')
            ->where('user_id', $profile->userId)
            ->limit(1)
            ->get()
            ->getRowArray();

        $encryptedRow = [
            'user_id'            => $profile->userId,
            'payout_method'      => $profile->payoutMethod,
            'account_holder_enc' => $this->encrypt($profile->accountHolder),
            'account_number_enc' => $this->encrypt($profile->accountNumber),
            'routing_code_enc'   => $profile->routingCode === null ? null : $this->encrypt($profile->routingCode),
        ];

        if ($existing === null) {
            $this->model->insert($encryptedRow);
        } else {
            $this->model->update((int) $existing['id'], $encryptedRow);
        }

        return $this->findByUserId($profile->userId) ?? $profile;
    }

    public function findByUserId(int $userId): ?CreatorPayoutProfile
    {
        $row = db()->table('creator_payout_profiles')
            ->select(self::SELECT_COLUMNS)
            ->where('user_id', $userId)
            ->limit(1)
            ->get()
            ->getRowArray();

        if ($row === null) {
            return null;
        }

        return CreatorPayoutProfile::fromRow([
            'id'            => $row['id'],
            'user_id'       => $row['user_id'],
            'payout_method' => $row['payout_method'],
            'account_holder' => $this->decrypt((string) $row['account_holder_enc']),
            'account_number' => $this->decrypt((string) $row['account_number_enc']),
            'routing_code'   => $row['routing_code_enc'] === null
                ? null
                : $this->decrypt((string) $row['routing_code_enc']),
            'created_at'    => $row['created_at'],
            'updated_at'    => $row['updated_at'],
        ]);
    }

    public function existsForUser(int $userId): bool
    {
        $row = db()->table('creator_payout_profiles')
            ->select('id')
            ->where('user_id', $userId)
            ->limit(1)
            ->get()
            ->getRowArray();

        return $row !== null;
    }

    /**
     * Lazy encrypter resolution so the service is only built (and the
     * environment key only demanded) when payout data is actually touched.
     */
    private function encrypter(): EncrypterInterface
    {
        return $this->encrypter ??= service('encrypter');
    }

    private function encrypt(string $plaintext): string
    {
        return base64_encode($this->encrypter()->encrypt($plaintext));
    }

    private function decrypt(string $storedCiphertext): string
    {
        $ciphertext = base64_decode($storedCiphertext, true);

        if ($ciphertext === false) {
            throw new RuntimeException('Stored payout ciphertext is not valid base64 (possible tampering).');
        }

        return $this->encrypter()->decrypt($ciphertext);
    }
}
