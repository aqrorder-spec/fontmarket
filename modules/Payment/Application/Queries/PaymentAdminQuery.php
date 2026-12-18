<?php

declare(strict_types=1);

namespace Modules\Payment\Application\Queries;

use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use Modules\Payment\Application\Contracts\PaymentAdminQueryInterface;
use Modules\Payment\Application\DTO\PaymentAttemptSummary;
use Modules\Payment\Domain\Contracts\PaymentAttemptRepositoryInterface;
use Modules\Payment\Domain\Entities\PaymentAttempt;

/**
 * Any-scope payment attempt reads (PAY-006) — implements the
 * module-internal PaymentAdminQueryInterface for the future Admin
 * monitor (wave 6 admin surface owns the permission gate; see the
 * interface docblock).
 *
 * @covers PAY-006
 */
final class PaymentAdminQuery implements PaymentAdminQueryInterface
{
    public function __construct(
        private readonly PaymentAttemptRepositoryInterface $attempts,
    ) {
    }

    /** @return list<PaymentAttemptSummary> attempt history for one order (newest first) */
    public function attemptsForOrder(int $orderId): array
    {
        return array_map(
            static fn (PaymentAttempt $attempt): PaymentAttemptSummary => PaymentAttemptSummary::fromRow($attempt->toArray()),
            $this->attempts->listForOrder($orderId),
        );
    }

    /**
     * @param array{status?: ?string, provider?: ?string, orderId?: ?int} $filters
     *
     * @return PageResult<PaymentAttemptSummary>
     */
    public function listAttempts(array $filters, PageRequest $page): PageResult
    {
        $rows = $this->attempts->listAttempts($filters, $page);

        return new PageResult(
            array_map(
                static fn (array $row): PaymentAttemptSummary => PaymentAttemptSummary::fromRow($row),
                $rows->items,
            ),
            $rows->page,
            $rows->perPage,
            $rows->total,
        );
    }
}
