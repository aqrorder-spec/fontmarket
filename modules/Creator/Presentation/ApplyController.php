<?php

declare(strict_types=1);

namespace Modules\Creator\Presentation;

use CodeIgniter\Controller;
use CodeIgniter\HTTP\ResponseInterface;
use RuntimeException;

/**
 * Creator application submission form (CRT-001).
 *
 * GET/POST /creator/apply (session). Validation via the controller-level
 * validate() (the ValidationTrait behavior shipped on CodeIgniter\Controller
 * in CI4 4.7), then ONE application service call; ViewModel arrays only.
 *
 * @covers CRT-001
 */
final class ApplyController extends Controller
{
    /**
     * Presentation-only status labels (no permission logic in views).
     */
    private const STATUS_LABELS = [
        'submitted'    => 'Submitted',
        'under_review' => 'Under review',
        'approved'     => 'Approved',
        'rejected'     => 'Rejected',
        'suspended'    => 'Suspended',
    ];

    /**
     * @return ResponseInterface|string
     */
    public function form(): ResponseInterface | string
    {
        $actor = service('actorContext');

        if ($actor === null || $actor->isGuest()) {
            return redirect()->to('/login');
        }

        $application = service('creatorApplicationRepository')->findLatestByUserId($actor->userId);

        return view('creator/apply', [
            'title'         => 'Become a creator',
            'application'   => $application === null ? null : $application->toArray(),
            'statusLabel'   => $application === null
                ? null
                : (self::STATUS_LABELS[$application->status->value] ?? $application->status->value),
            'errors'        => session()->getFlashdata('errors') ?? [],
            'success'       => session()->getFlashdata('success') ?? null,
            'duplicate'      => (bool) (session()->getFlashdata('duplicate') ?? false),
            'duplicateReason' => (string) (session()->getFlashdata('duplicateReason') ?? ''),
        ]);
    }

    /**
     * @return ResponseInterface
     */
    public function submit(): ResponseInterface
    {
        $actor = service('actorContext');

        if ($actor === null || $actor->isGuest()) {
            return redirect()->to('/login');
        }

        $rules = [
            'display_name' => ['required', 'max_length[120]'],
            'portfolio_url' => ['permit_empty', 'max_length[255]', 'valid_url'],
            'motivation'    => ['permit_empty', 'max_length[2000]'],
        ];

        if (! $this->validate($rules)) {
            return redirect()->to('/creator/apply')
                ->withInput()
                ->with('errors', $this->validator->getErrors());
        }

        $displayName = (string) $this->request->getPost('display_name');
        $portfolioUrl = $this->request->getPost('portfolio_url');
        $motivation   = $this->request->getPost('motivation');

        try {
            service('submitApplication')->handle(
                $actor,
                $displayName,
                is_string($portfolioUrl) ? $portfolioUrl : null,
                is_string($motivation) ? $motivation : null,
            );
        } catch (RuntimeException $exception) {
            // Duplicate in-flight application (CRT-001 duplicate policy).
            return redirect()->to('/creator/apply')
                ->with('duplicate', true)
                ->with('duplicateReason', $exception->getMessage());
        }

        return redirect()->to('/creator/apply')
            ->with('success', 'Your creator application has been submitted and is awaiting review.');
    }
}
