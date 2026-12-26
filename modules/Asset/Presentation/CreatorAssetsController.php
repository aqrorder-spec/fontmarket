<?php

declare(strict_types=1);

namespace Modules\Asset\Presentation;

use CodeIgniter\Controller;
use CodeIgniter\HTTP\ResponseInterface;
use Common\Authorization\AuthorizationDeniedException;
use Common\Authorization\Permissions;
use Common\Pagination\PageRequest;
use Modules\Asset\Application\DTO\UploadSessionProgress;
use Modules\Asset\Config\AssetRules;
use Modules\Asset\Domain\Exceptions\AssetNotFound;
use Modules\Asset\Domain\Exceptions\AssetRejected;
use Modules\Asset\Domain\Exceptions\InvalidUploadState;
use Modules\Asset\Infrastructure\Adapters\Storage\StorageAdapterException;

/**
 * Creator upload area controller (STR-002..STR-007; PRD §11.2 routes).
 *
 *   GET  /creator/assets                       index: asset + version list
 *   GET  /creator/assets/upload                upload form + session
 *                                              progress + version list
 *   POST /creator/assets/upload-intents        initiate session
 *   POST /creator/assets/sessions/{id}/complete complete with the file
 *
 * Validation via the controller-level validate() (ValidationTrait behavior
 * on CodeIgniter\Controller, CI4 4.7), then ONE application service call
 * per action; ViewModel arrays only (capability flags computed here —
 * RBAC-REQ-02; no permission logic in views).
 *
 * @covers STR-002 STR-004 STR-006 STR-007
 */
final class CreatorAssetsController extends Controller
{
    /**
     * @return ResponseInterface|string
     */
    public function index(): ResponseInterface | string
    {
        $actor = service('actorContext');

        if ($actor === null || $actor->isGuest()) {
            return redirect()->to('/login');
        }

        try {
            // One snapshot check before rendering (403 denied state block).
            service('authorizer')->requirePermission(Permissions::ASSETS_UPLOAD);
            $permissionDenied = false;
        } catch (AuthorizationDeniedException) {
            $permissionDenied = true;
        }

        $page = PageRequest::fromQuery(
            (array) $this->request->getGet(),
            ['created', 'id'],
            'created',
        );

        $result = service('assetQuery')->listByOwner((int) $actor->userId, $page);

        $labels = \Modules\Asset\Application\Queries\AssetQuery::statusLabels();

        $rows = array_map(
            static fn (array $row): array => $row + ['status_label' => $labels[$row['latest_status']] ?? $row['latest_status']],
            array_map(
                static fn ($summary): array => $summary->toArray(),
                $result->items,
            ),
        );

        return view('creator/assets/index', [
            'title'            => 'Your assets',
            'permissionDenied' => $permissionDenied,
            'assets'           => $rows,
            'pagination'       => [
                'page'        => $result->page,
                'perPage'     => $result->perPage,
                'total'       => $result->total,
                'totalPages'  => $result->totalPages(),
                'hasPrevious' => $result->hasPrevious(),
                'hasNext'     => $result->hasNext(),
            ],
            'errors'  => session()->getFlashdata('errors') ?? [],
            'success' => session()->getFlashdata('success') ?? null,
        ]);
    }

    /**
     * @return ResponseInterface|string
     */
    public function upload(): ResponseInterface | string
    {
        $actor = service('actorContext');

        if ($actor === null || $actor->isGuest()) {
            return redirect()->to('/login');
        }

        try {
            service('authorizer')->requirePermission(Permissions::ASSETS_UPLOAD);
            $permissionDenied = false;
        } catch (AuthorizationDeniedException) {
            $permissionDenied = true;
        }

        /** @var list<UploadSessionProgress> $sessions */
        $sessions = service('assetQuery')->activeSessions((int) $actor->userId);

        $labels = \Modules\Asset\Application\Queries\AssetQuery::statusLabels();

        $sessionRows = array_map(
            static fn (UploadSessionProgress $progress): array => $progress->toArray() + [
                'status_label' => $labels[$progress->status] ?? $progress->status,
            ],
            $sessions,
        );

        $recentVersions = array_map(
            static fn (array $row): array => $row + ['status_label' => $labels[$row['status'] ?? ''] ?? ($row['status'] ?? '')],
            service('assetQuery')->recentVersionsByOwner((int) $actor->userId),
        );

        return view('creator/assets/upload', [
            'title'            => 'Upload assets',
            'permissionDenied' => $permissionDenied,
            'sessions'         => $sessionRows,
            'recentVersions'   => $recentVersions,
            'assetClasses'     => \Modules\Asset\Domain\Enums\AssetVisibility::finalClassValues(),
            'kinds'            => AssetRules::KINDS,
            'allowedFormats'   => AssetRules::allowedExtensions(),
            'maxUploadMb'      => (int) (AssetRules::MAX_UPLOAD_BYTES / 1048576),
            'errors'           => session()->getFlashdata('errors') ?? [],
            'success'          => session()->getFlashdata('success') ?? null,
        ]);
    }

    /**
     * POST /creator/assets/upload-intents (PRD §11.2 route name).
     *
     * @return ResponseInterface
     */
    public function initiate(): ResponseInterface
    {
        $actor = service('actorContext');

        if ($actor === null || $actor->isGuest()) {
            return redirect()->to('/login');
        }

        $rules = [
            'asset_class'  => ['required', 'in_list[' . implode(',', \Modules\Asset\Domain\Enums\AssetVisibility::finalClassValues()) . ']'],
            'kind'         => ['required', 'in_list[' . implode(',', AssetRules::KINDS) . ']'],
            'extension'    => ['required', 'in_list[' . implode(',', AssetRules::allowedExtensions()) . ']'],
            'declared_size' => ['permit_empty', 'is_natural'],
            'declared_checksum' => ['permit_empty', 'exact_length[64]', 'alpha_numeric'],
            'original_filename' => ['permit_empty', 'max_length[255]'],
            'product_id'   => ['permit_empty', 'is_natural_no_zero'],
        ];

        if (! $this->validate($rules)) {
            return redirect()->to('/creator/assets/upload')
                ->withInput()
                ->with('errors', $this->validator->getErrors());
        }

        try {
            $session = service('initiateUploadSession')->handle(
                $actor,
                finalClass: (string) $this->request->getPost('asset_class'),
                kind: (string) $this->request->getPost('kind'),
                extension: (string) $this->request->getPost('extension'),
                declaredSizeBytes: $this->nullableIntPost('declared_size'),
                declaredChecksum: $this->nullablePost('declared_checksum'),
                originalFilename: $this->nullablePost('original_filename'),
                productId: $this->nullableIntPost('product_id'),
                sessionTtlSeconds: AssetRules::SESSION_TTL_SECONDS,
            );
        } catch (AuthorizationDeniedException) {
            // Authoritative use-case denial (RBAC-REQ-03): 403 denied state
            // (same posture as the License module's admin surface).
            return $this->renderDenied();
        } catch (\InvalidArgumentException $exception) {
            return redirect()->to('/creator/assets/upload')
                ->withInput()
                ->with('errors', [$exception->getMessage()]);
        }

        return redirect()->to('/creator/assets/upload')
            ->with('success', sprintf(
                'Upload session #%d started — send the file bytes to complete it.',
                $session->id ?? 0,
            ));
    }

    /**
     * GET /creator/assets/sessions/{id}/capability (S3-M02 — the JSON
     * surface the browser direct-upload flow consumes).
     *
     * The presigned URL is a short-TTL bearer credential: it lives ONLY in
     * this response (never persisted, never logged — AST-DC-07 redaction
     * posture). The local/proxied adapter answers the fallback payload
     * (`mode: proxied`, `upload: null`) and the client keeps using the
     * multipart path.
     */
    public function capability(int $sessionId): ResponseInterface
    {
        $actor = service('actorContext');

        if ($actor === null || $actor->isGuest()) {
            return redirect()->to('/login');
        }

        try {
            $capability = service('issueUploadCapability')->handle($actor, $sessionId);
        } catch (AuthorizationDeniedException) {
            return $this->jsonError(403, 'denied');
        } catch (AssetNotFound) {
            // Foreign/unknown sessions resolve the same 404 (no existence
            // reveal — the CompleteUploadSession posture).
            return $this->jsonError(404, 'not_found');
        } catch (InvalidUploadState $exception) {
            return $this->jsonError(409, $exception->getMessage());
        }

        if ($capability === null) {
            return $this->response->setStatusCode(200)->setJSON([
                'mode'        => 'proxied',
                'session_id' => $sessionId,
                'upload'     => null,
                'constraints' => [
                    'max_bytes'          => \Modules\Asset\Config\AssetRules::MAX_UPLOAD_BYTES,
                    'checksum_algorithm' => 'SHA256',
                ],
            ]);
        }

        return $this->response->setStatusCode(200)->setJSON($capability->toArray());
    }

    /**
     * POST /creator/assets/sessions/{id}/complete (PRD §11.2 shape
     * POST /creator/assets/{id}/complete; {id} = upload session id).
     *
     * TWO modes (S3-M02): with a multipart file the classic proxied path
     * runs (PHP reads the temp file); WITHOUT a file the DIRECT mode runs —
     * the browser already PUT the bytes through the presigned capability
     * and the command verifies the stored object (existence, size, then
     * checksum) before sealing.
     */
    public function complete(int $sessionId): ResponseInterface
    {
        $actor = service('actorContext');

        if ($actor === null || $actor->isGuest()) {
            return redirect()->to('/login');
        }

        $file = $this->request->getFile('asset_file');

        if ($file === null) {
            // DIRECT mode: NO file part at all — the bytes are already at
            // the session's staging key through the presigned PUT. (A file
            // part that exists but failed upload validation stays on the
            // multipart path below — its own error surface.)
            try {
                service('completeUploadSession')->handle($actor, $sessionId);

                service('processUploadSession')->handle($actor, $sessionId);
            } catch (AuthorizationDeniedException) {
                return $this->renderDenied();
            } catch (AssetNotFound $exception) {
                return redirect()->to('/creator/assets/upload')
                    ->with('errors', [$exception->getMessage()]);
            } catch (InvalidUploadState $exception) {
                return redirect()->to('/creator/assets/upload')
                    ->with('errors', [$exception->getMessage()]);
            } catch (AssetRejected $exception) {
                return redirect()->to('/creator/assets/upload')
                    ->with('errors', [$exception->getMessage()]);
            } catch (StorageAdapterException $exception) {
                return redirect()->to('/creator/assets/upload')
                    ->with('errors', ['Storage backend rejected the upload. Try again.']);
            }

            return redirect()->to('/creator/assets')
                ->with('success', 'Upload completed — the file passed inspection and is ready.');
        }

        $maxKb = (string) (int) (AssetRules::MAX_UPLOAD_BYTES / 1024);

        $rules = [
            'asset_file' => ['label[Asset file]', 'uploaded[asset_file]', 'max_size[asset_file,' . $maxKb . ']'],
        ];

        if (! $this->validate($rules)) {
            return redirect()->to('/creator/assets/upload')
                ->withInput()
                ->with('errors', $this->validator->getErrors());
        }

        if (! $file->isValid()) {
            return redirect()->to('/creator/assets/upload')
                ->with('errors', ['The uploaded file could not be read.']);
        }

        try {
            service('completeUploadSession')->handle(
                $actor,
                $sessionId,
                $file->getTempName(),
            );

            // Synchronous MVP processing; owner deployments with a real AV
            // run ProcessUploadSession from a queue worker instead
            // (STR-006 NEEDS_REVIEW — see the command docblock).
            service('processUploadSession')->handle($actor, $sessionId);
        } catch (AuthorizationDeniedException) {
            // Authoritative use-case denial (RBAC-REQ-03): 403 denied state.
            return $this->renderDenied();
        } catch (AssetNotFound $exception) {
            return redirect()->to('/creator/assets/upload')
                ->with('errors', [$exception->getMessage()]);
        } catch (InvalidUploadState $exception) {
            return redirect()->to('/creator/assets/upload')
                ->with('errors', [$exception->getMessage()]);
        } catch (AssetRejected $exception) {
            // Terminal rejection: invalid file can never be published
            // (STR-004/STR-006) — reason recorded on the session row.
            return redirect()->to('/creator/assets/upload')
                ->with('errors', [$exception->getMessage()]);
        } catch (StorageAdapterException $exception) {
            return redirect()->to('/creator/assets/upload')
                ->with('errors', ['Storage backend rejected the upload. Try again.']);
        }

        return redirect()->to('/creator/assets')
            ->with('success', 'Upload completed — the file passed inspection and is ready.');
    }

    /**
     * JSON error envelope for the capability endpoint.
     */
    private function jsonError(int $status, string $message): ResponseInterface
    {
        return $this->response
            ->setStatusCode($status)
            ->setJSON(['error' => $message]);
    }

    /**
     * 403 denied state (RBAC-REQ-03; the upload view carries its own
     * permission-denied block). No exception text leaks to the client.
     */
    private function renderDenied(): ResponseInterface
    {
        return $this->response
            ->setStatusCode(403)
            ->setBody(view('creator/assets/upload', [
                'title'            => 'Upload assets',
                'permissionDenied' => true,
                'sessions'         => [],
                'recentVersions'   => [],
                'assetClasses'     => [],
                'kinds'            => [],
                'allowedFormats'   => [],
                'maxUploadMb'      => 0,
                'errors'           => [],
                'success'          => null,
            ]));
    }

    /**
     * Optional POST field as nullable int.
     */
    private function nullableIntPost(string $field): ?int
    {
        $value = $this->request->getPost($field);

        return is_string($value) && $value !== '' ? (int) $value : null;
    }

    /**
     * Optional POST field as nullable string.
     */
    private function nullablePost(string $field): ?string
    {
        $value = $this->request->getPost($field);

        return is_string($value) && $value !== '' ? $value : null;
    }
}
