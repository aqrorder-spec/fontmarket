<?php

declare(strict_types=1);

namespace Modules\Payment\Application\Contracts;

use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use Modules\Payment\Application\DTO\PaymentAttemptSummary;

/**
 * Any-scope payment attempt reads for the future Admin monitor
 * (PAY-006 operational visibility; REA-MAP §4.6 payment side).
 *
 * Permission contract (frozen-seam posture): this interface is
 * MODULE-INTERNAL. The admin surface (Admin module, wave 6) that
 * consumes it checks ORDERS_ANY_READ / its own finance permission at
 * ITS boundary before calling — the query performs no permission math
 * and returns any-scope rows.
 *
 * @covers PAY-006
 */
interface PaymentAdminQueryInterface
{
    /** @return list<PaymentAttemptSummary> attempt history for one order (newest first) */
    public function attemptsForOrder(int $orderId): array;

    /**
     * @param array{status?: ?string, provider?: ?string, orderId?: ?int} $filters
     *
     * @return PageResult<PaymentAttemptSummary>
     */
    public function listAttempts(array $filters, PageRequest $page): PageResult;
}
