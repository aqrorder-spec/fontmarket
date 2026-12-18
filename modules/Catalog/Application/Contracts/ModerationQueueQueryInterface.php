<?php

declare(strict_types=1);

namespace Modules\Catalog\Application\Contracts;

use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use Modules\Catalog\Application\DTO\ModerationProductRow;

/**
 * Cross-module read contract over the moderation queue (CAT-007; REA-MAP §3
 * "ModerationQueue"). Consumers: the admin moderation surface in this
 * module and the future Admin module (operational workflows) — PRD §8.3
 * explicit Query Contract.
 *
 * FROZEN SEAM: adding methods later is backward-compatible; changing these
 * signatures is not.
 */
interface ModerationQueueQueryInterface
{
    /**
     * Products awaiting moderator action: submitted, under_review and
     * suspended (the actionable scope of the CAT-007 machine).
     *
     * @return PageResult<ModerationProductRow>
     */
    public function listQueue(PageRequest $page): PageResult;
}
