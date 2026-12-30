<?php

declare(strict_types=1);

namespace Modules\Admin\Presentation\Admin;

use CodeIgniter\Controller;

use Common\Authorization\Permissions;
use Common\Pagination\PageRequest;
use DateTimeImmutable;
use Modules\Admin\Config\Services;

/**
 * Audit viewer — GET /admin/audit (PRD §6.14 ADM; ADR-0012).
 *
 * ADMIN_AUDIT_READ-gated; paginated newest-first with an optional filter
 * form (action, actorId, targetType, since date). Read-only page: no
 * forms with side effects, hence no CSRF tokens (PRD §27 discipline —
 * csrf only on state-changing forms).
 *
 * @covers ADM (audit viewer)
 */
final class AuditController extends Controller
{
    public function index(): string
    {
        service('authorizer')->requirePermission(Permissions::ADMIN_AUDIT_READ);

        $query = service('request')->getGet();

        $filters = [
            'action'     => self::textFilter($query['action'] ?? null),
            'actorId'    => self::intFilter($query['actorId'] ?? null),
            'targetType' => self::textFilter($query['targetType'] ?? null),
            'since'      => self::dateFilter($query['since'] ?? null),
        ];

        $page = PageRequest::fromQuery($query, [], 'newest');

        $result = Services::auditLogQuery()->list($filters, $page);

        return view('admin/admin/audit', [
            'entries'    => $result->items,
            'page'       => $page,
            'total'      => $result->total,
            'totalPages' => $result->totalPages(),
            'hasPrev'    => $result->hasPrevious(),
            'hasNext'    => $result->hasNext(),
            // Form values: the filter state re-rendered into the GET form.
            'form'       => [
                'action'     => (string) ($filters['action'] ?? ''),
                'actorId'    => (string) ($filters['actorId'] ?? ''),
                'targetType' => (string) ($filters['targetType'] ?? ''),
                'since'      => $filters['since'] instanceof DateTimeImmutable
                    ? $filters['since']->format('Y-m-d')
                    : '',
            ],
        ]);
    }

    /**
     * Bounded text filter: trimmed, hard-cut to a sane length; null when empty.
     */
    private static function textFilter(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $text = trim(mb_substr($value, 0, 191));

        return $text === '' ? null : $text;
    }

    /** Positive int filter; null for empty/invalid input (no errors page). */
    private static function intFilter(mixed $value): ?int
    {
        if (! is_numeric($value)) {
            return null;
        }

        $int = (int) $value;

        return $int > 0 ? $int : null;
    }

    /**
     * 'Y-m-d' date filter; null for empty/invalid input.
     *
     * PM-RIDER-01 (PM-AUD-05 §5.7, 2026-12-30): ROLLED dates are invalid —
     * `createFromFormat('Y-m-d', '2026-02-31')` happily normalizes to March
     * 3rd and silently moved the operator's window; the round-trip check
     * rejects any input that does not re-format to itself (the filter is
     * then ignored, never silently reinterpreted).
     */
    private static function dateFilter(mixed $value): ?DateTimeImmutable
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        $date = DateTimeImmutable::createFromFormat('Y-m-d', $value);

        if ($date === false) {
            return null;
        }

        return $date->format('Y-m-d') === $value ? $date : null;
    }
}
