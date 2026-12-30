<?php

declare(strict_types=1);

namespace Modules\Creator\Presentation;

use CodeIgniter\Controller;
use CodeIgniter\HTTP\ResponseInterface;
use Modules\Creator\Domain\Exceptions\PayoutReAuthenticationRequired;

/**
 * Creator payout profile form (CRT-005).
 *
 * GET/POST /creator/payout (session). One application service call
 * (SavePayoutProfile) which re-verifies ownership (CRT-004),
 * RE-AUTHENTICATES the actor (PM-RIDER-01 / PM5-CRE-04c: the current
 * password must be re-confirmed before the change, PRD :1104) and stores
 * sensitive fields encrypted at rest. The GET view is MASKED by design:
 * it only shows a "saved/updated" state and empty field inputs — payout
 * account values are never echoed back (also never withInput()).
 *
 * @covers CRT-004 CRT-005
 */
final class PayoutProfileController extends Controller
{
    /**
     * @return ResponseInterface|string
     */
    public function form(): ResponseInterface | string
    {
        $actor = service('actorContext');

        if ($actor === null || $actor->isGuest()) {
            return redirect()->to('/login');
        }

        $hasSaved = service('creatorPayoutProfileRepository')->existsForUser($actor->userId);

        return view('creator/payout', [
            'title'     => 'Payout profile',
            'hasSaved'  => $hasSaved,
            'errors'    => session()->getFlashdata('errors') ?? [],
            'success'   => session()->getFlashdata('success') ?? null,
        ]);
    }

    /**
     * @return ResponseInterface
     */
    public function save(): ResponseInterface
    {
        $actor = service('actorContext');

        if ($actor === null || $actor->isGuest()) {
            return redirect()->to('/login');
        }

        // Field labels mirror the entity columns; values are provider-generic
        // (channel labels TBD DEC-011) — no invented business data. The
        // current_password field carries the re-authentication credential
        // (PM5-CRE-04c) — validated as present here; VERIFIED inside the
        // command (the authoritative gate).
        $rules = [
            'payout_method'    => ['required', 'max_length[64]'],
            'account_holder'  => ['required', 'max_length[255]'],
            'account_number'  => ['required', 'max_length[64]'],
            'routing_code'    => ['permit_empty', 'max_length[64]'],
            'current_password' => ['required', 'max_length[255]'],
        ];

        if (! $this->validate($rules)) {
            // withInput() deliberately NOT used: sensitive values must never
            // be echoed back into the form (CRT-005 display rule).
            return redirect()->to('/creator/payout')
                ->with('errors', $this->validator->getErrors());
        }

        try {
            service('savePayoutProfile')->handle(
                $actor,
                $actor->userId,
                (string) $this->request->getPost('payout_method'),
                (string) $this->request->getPost('account_holder'),
                (string) $this->request->getPost('account_number'),
                (string) $this->request->getPost('current_password'),
                $this->nullablePost('routing_code'),
            );
        } catch (PayoutReAuthenticationRequired $refused) {
            // PM5-CRE-04c: the credential did not verify — the profile is
            // untouched and the actor must re-confirm the password.
            return redirect()->to('/creator/payout')
                ->with('errors', [$refused->getMessage()]);
        }

        return redirect()->to('/creator/payout')
            ->with('success', 'Your payout profile has been saved.');
    }

    /**
     * Optional POST field as nullable string.
     */
    private function nullablePost(string $field): ?string
    {
        $value = $this->request->getPost($field);

        return is_string($value) ? $value : null;
    }
}
