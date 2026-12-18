<?php

declare(strict_types=1);

namespace Modules\Identity\Infrastructure;

use CodeIgniter\Shield\Entities\User;
use Throwable;

/**
 * THE ONLY class in the Identity module that touches Shield APIs directly
 * (ADR-0005; ADR-0014 install gate). Every Shield-specific call lives
 * here, so vendor drift is a one-file fix. Application/domain/presentation
 * code depends on this seam's neutral surface only — no Shield entity or
 * guard type ever crosses it.
 *
 * Allowed stable surface (documented Shield 1.2 API):
 *   service('auth') / auth()->check() / auth()->user() / auth()->logout()
 *   auth()->getProvider() (the Shield UserModel) + CI4 Model methods.
 *
 * @todo NEEDS_REVIEW (ADR-0014): Shield 1.2 has no local vendor source in
 *       this workspace; the @todo-marked calls below carry best-known
 *       signatures and MUST be verified at the composer install gate.
 */
final class ShieldUserRepository
{
    /**
     * Credential check + session login (AUTH-001/AUTH-003).
     *
     * The caller (LoginController) renders one generic error for FALSE —
     * never a reason-specific one (no user enumeration).
     *
     * @todo NEEDS_REVIEW (ADR-0014): `attempt()` on Shield's session guard;
     *       expected to return an auth result object with isOK(). Shield
     *       regenerates the session id on successful login (AUTH-003).
     */
    public function attemptLogin(string $email, string $password): bool
    {
        try {
            $result = service('auth')->attempt(['email' => $email, 'password' => $password], false);

            if (is_object($result) && method_exists($result, 'isOK')) {
                return $result->isOK();
            }

            return (bool) $result;
        } catch (Throwable $failure) {
            // Backend failure is logged with the correlation id (already in
            // the log context via Common\Log\CorrelationId middleware);
            // never expose internals to the caller.
            log_message('error', '[identity] login backend failure: {msg}', [
                'msg' => $failure->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Creates the Shield user (AUTH-001: password hashed by the framework —
     * Shield hashes on save; the plaintext is never stored or logged).
     *
     * @return int new users.id
     *
     * @throws Throwable rethrows persistence/validation failures so the
     *         RegisterUser transaction rolls back
     */
    public function createUser(string $email, string $username, string $password): int
    {
        $provider = service('auth')->getProvider();

        $user = new User();
        $user->fill([
            'username' => $username,
            'email'    => $email,
            'password' => $password,
        ]);

        $provider->save($user);

        return (int) $provider->getInsertID();
    }

    /**
     * Idempotent group grant. Returns TRUE when newly added, FALSE when the
     * user already has the group (or does not exist) — callers treat both
     * as success (see GrantCreatorGroup / RegisterUser).
     *
     * @todo NEEDS_REVIEW (ADR-0014): Shield User entity group API
     *       (addGroup/getGroups) — verify exact method names at install.
     */
    public function addToGroup(int $userId, string $group): bool
    {
        try {
            $provider = service('auth')->getProvider();

            $user = $provider->find($userId);

            if ($user === null) {
                log_message('warning', '[identity] group grant for missing user skipped: {id}', ['id' => $userId]);

                return false;
            }

            $groups = method_exists($user, 'getGroups') ? (array) $user->getGroups() : [];

            if (in_array($group, $groups, true)) {
                return false; // idempotent no-op
            }

            $user->addGroup($group);

            return true;
        } catch (Throwable $failure) {
            log_message('error', '[identity] group grant failed for user#{id}: {msg}', [
                'id'  => $userId,
                'msg' => $failure->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * @return string|null account email, null when the user does not exist
     */
    public function emailOf(int $userId): ?string
    {
        $user = service('auth')->getProvider()->find($userId);

        return $user === null ? null : (string) $user->email;
    }

    /**
     * @return list<string> Shield group names (empty for missing users)
     */
    public function groupsOf(int $userId): array
    {
        $user = service('auth')->getProvider()->find($userId);

        if ($user === null || ! method_exists($user, 'getGroups')) {
            return [];
        }

        return (array) $user->getGroups();
    }

    /**
     * @return int|null id of the currently authenticated user, null for guests
     */
    public function currentUserId(): ?int
    {
        $auth = service('auth');

        if (! $auth->check() || $auth->user() === null) {
            return null;
        }

        return (int) $auth->user()->id;
    }

    /**
     * AUTH-003: logout invalidates the session (Shield's logout clears the
     * session identity and regenerates).
     */
    public function logoutCurrentUser(): void
    {
        service('auth')->logout();
    }

    /**
     * Password reset request (AUTH-002: expiring token, stored hashed by
     * Shield — never plaintext). Silent for unknown emails so the caller
     * can respond generically (AUTH-001 no-enumeration).
     *
     * Token delivery is the Notification module's job (ADR-0011 outbox);
     * until it lands the token is generated and stored but no email is
     * sent — the token VALUE is never logged (AUTH-005).
     *
     * @todo NEEDS_REVIEW (ADR-0014): Shield's reset-token generation API
     *       (User::generateResetToken + findByEmail on the provider) —
     *       verify at install; email copy/content is a Notification-module
     *       decision (DEC register: no invented business wording).
     */
    public function requestPasswordReset(string $email): void
    {
        try {
            $provider = service('auth')->getProvider();

            $user = $provider->findByEmail($email);

            if ($user === null) {
                return; // silent: no user enumeration
            }

            $user->generateResetToken();
            $provider->save($user);
        } catch (Throwable $failure) {
            log_message('error', '[identity] password reset request failure: {msg}', [
                'msg' => $failure->getMessage(),
            ]);
        }
    }

    /**
     * Consumes a reset token and sets the new hashed password (AUTH-002:
     * expiring, single-use-per-policy token verified by Shield).
     *
     * @return bool TRUE when the token was valid and the password changed
     */
    public function resetPassword(string $email, string $token, string $password): bool
    {
        /**
         * @todo NEEDS_REVIEW (ADR-0014): Shield's token verification +
         *       password reset API (User::verifyResetToken + password
         *       re-hashed on save). Exact signatures verified at the
         *       composer install gate; drift fix is isolated here.
         */
        try {
            $provider = service('auth')->getProvider();

            $user = $provider->findByEmail($email);

            if ($user === null || ! method_exists($user, 'verifyResetToken')) {
                return false;
            }

            if (! $user->verifyResetToken($token)) {
                return false;
            }

            $user->fill(['password' => $password]);
            $user->clearResetToken();
            $provider->save($user);

            return true;
        } catch (Throwable $failure) {
            log_message('error', '[identity] password reset failure: {msg}', [
                'msg' => $failure->getMessage(),
            ]);

            return false;
        }
    }
}
