<?php

declare(strict_types=1);

namespace Modules\Creator\Presentation;

use CodeIgniter\Controller;
use CodeIgniter\HTTP\ResponseInterface;
use Modules\Creator\Domain\Exceptions\StoreSlugTaken;

/**
 * Creator store profile form (CRT-002 + CRT-004).
 *
 * GET/POST /creator/store (session). One application service call
 * (UpdateStore) which re-verifies ownership (IDOR) before any write.
 * The slug stays editable after publish (no PRD immutability rule).
 *
 * @covers CRT-002 CRT-004
 */
final class StoreController extends Controller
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

        $store        = service('creatorStoreRepository')->findByUserId($actor->userId);
        $application  = service('creatorApplicationRepository')->findLatestByUserId($actor->userId);

        return view('creator/store', [
            'title'        => 'Your store profile',
            'store'        => $store === null ? null : $store->toArray(),
            'hasApplication' => $application !== null,
            'errors'       => session()->getFlashdata('errors') ?? [],
            'slugError'    => session()->getFlashdata('slugError') ?? null,
            'success'      => session()->getFlashdata('success') ?? null,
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

        $rules = [
            'slug'         => ['required', 'max_length[120]', 'regex_match[/^[a-z0-9]+(?:-[a-z0-9]+)*$/]'],
            'display_name' => ['required', 'max_length[120]'],
            'tagline'      => ['permit_empty', 'max_length[160]'],
            // PM-RIDER-01 (§3.4): bio gains the length bound (the module's
            // own motivation precedent, max_length[2000]; the column is TEXT
            // so the DB never truncated — the form was the only guard).
            'bio'          => ['permit_empty', 'max_length[2000]'],
        ];

        if (! $this->validate($rules)) {
            return redirect()->to('/creator/store')
                ->withInput()
                ->with('errors', $this->validator->getErrors());
        }

        try {
            service('updateStore')->handle(
                $actor,
                $actor->userId,
                (string) $this->request->getPost('slug'),
                (string) $this->request->getPost('display_name'),
                $this->nullablePost('tagline'),
                $this->nullablePost('bio'),
            );
        } catch (StoreSlugTaken $exception) {
            return redirect()->to('/creator/store')
                ->withInput()
                ->with('slugError', $exception->getMessage());
        }

        return redirect()->to('/creator/store')
            ->with('success', 'Your store profile has been saved.');
    }

    /**
     * Optional POST field as nullable string ('' treated as null by the use case).
     */
    private function nullablePost(string $field): ?string
    {
        $value = $this->request->getPost($field);

        return is_string($value) ? $value : null;
    }
}
