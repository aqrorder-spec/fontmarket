<?php

declare(strict_types=1);

namespace Modules\Creator\Infrastructure\Repositories;

use CodeIgniter\Encryption\EncrypterInterface;
use Common\Persistence\UniqueKeyViolation;
use Modules\Creator\Domain\Contracts\CreatorPayoutProfileRepositoryInterface;
use Modules\Creator\Domain\Entities\CreatorPayoutProfile;
use Modules\Creator\Domain\Exceptions\DuplicatePayoutProfile;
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
 * PM-RIDER-01 (PM-AUD-05 PM5-CRE-04b, 2026-12-30): every ciphertext now
 * BINDS its context into the plaintext — "<user_id>|<column>|" rides
 * ahead of the value and is VERIFIED at decrypt. A swapped column or a
 * replayed foreign row (an attacker with DB write access) no longer
 * validates: the binding mismatch fails closed exactly like the
 * base64/tamper posture below. Pre-production, no ciphertext migration
 * path exists (dev rows simply re-save).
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
            'account_holder_enc' => $this->encrypt($profile->accountHolder, $this->binding($profile->userId, 'account_holder_enc')),
            'account_number_enc' => $this->encrypt($profile->accountNumber, $this->binding($profile->userId, 'account_number_enc')),
            'routing_code_enc'   => $profile->routingCode === null ? null : $this->encrypt($profile->routingCode, $this->binding($profile->userId, 'routing_code_enc')),
        ];

        if ($existing === null) {
            // PM-RIDER-03 (PM5-CRE-04a, the CRE-01 recipe): the concurrent
            // first-save race is classified — two connections that both
            // read "no existing row" and both insert leave exactly one row
            // (UNIQUE(user_id) is the floor); the loser answers the typed
            // refusal on BOTH CI4 shapes, verified by this repository's own
            // re-read (a unique hit is the signal a row exists — never
            // proof this save landed). Anything else propagates.
            try {
                $inserted = $this->model->insert($encryptedRow);
            } catch (\Throwable $failure) {
                if (UniqueKeyViolation::onTable($failure, 'creator_payout_profiles')
                    && $this->findByUserId($profile->userId) !== null) {
                    throw DuplicatePayoutProfile::forUser($profile->userId);
                }

                throw $failure;
            }

            if ($inserted === false
                && $this->findByUserId($profile->userId) !== null) {
                throw DuplicatePayoutProfile::forUser($profile->userId);
            }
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
            'account_holder' => $this->decrypt((string) $row['account_holder_enc'], $this->binding((int) $row['user_id'], 'account_holder_enc')),
            'account_number' => $this->decrypt((string) $row['account_number_enc'], $this->binding((int) $row['user_id'], 'account_number_enc')),
            'routing_code'   => $row['routing_code_enc'] === null
                ? null
                : $this->decrypt((string) $row['routing_code_enc'], $this->binding((int) $row['user_id'], 'routing_code_enc')),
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
     * PM5-CRE-04b: the binding string a ciphertext must carry — the user
     * and the column it belongs to, "<user_id>|<column>|". The trailing
     * separator makes the value-side split a single prefix test (neither
     * side of the binding can contain the separator: an integer id and a
     * fixed column literal).
     */
    private function binding(int $userId, string $column): string
    {
        return $userId . '|' . $column . '|';
    }

    /**
     * Lazy encrypter resolution so the service is only built (and the
     * environment key only demanded) when payout data is actually touched.
     */
    private function encrypter(): EncrypterInterface
    {
        return $this->encrypter ??= service('encrypter');
    }

    /**
     * PM5-CRE-04b: the binding rides INSIDE the plaintext (ahead of the
     * value) — encrypt-then-MAC already guards integrity; this additionally
     * binds CONTEXT so a swapped column or a replayed foreign row fails at
     * decrypt.
     */
    private function encrypt(string $plaintext, string $binding): string
    {
        return base64_encode($this->encrypter()->encrypt($binding . $plaintext));
    }

    private function decrypt(string $storedCiphertext, string $binding): string
    {
        $ciphertext = base64_decode($storedCiphertext, true);

        if ($ciphertext === false) {
            throw new RuntimeException('Stored payout ciphertext is not valid base64 (possible tampering).');
        }

        $plaintext = $this->encrypter()->decrypt($ciphertext);

        if (! str_starts_with($plaintext, $binding)) {
            // PM5-CRE-04b: the ciphertext's context binding does not match
            // this (user, column) — a column swap or a foreign row replay.
            throw new RuntimeException(
                'Stored payout ciphertext does not match its expected context binding (possible row or column swap).',
            );
        }

        return substr($plaintext, strlen($binding));
    }
}
