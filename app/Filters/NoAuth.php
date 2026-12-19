<?php

declare(strict_types=1);

namespace App\Filters;

use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Guest-only filter.
 *
 * Shield 1.x ships auth/permission/group filters but dropped the legacy
 * `NoAuth` guest filter from its filter set; FontMarket keeps the `noauth`
 * alias (used by the Identity `auth` route group) as a local class.
 *
 * Signed-in visitors are bounced to the home dashboard; guests pass through.
 */
final class NoAuth implements FilterInterface
{
    /** @param RequestInterface $request @param array|null $arguments */
    public function before(RequestInterface $request, $arguments = null)
    {
        if (auth()->loggedIn()) {
            return redirect()->to('/');
        }

        return null;
    }

    /** @param RequestInterface $request @param ResponseInterface $response @param array|null $arguments */
    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        return $response;
    }
}
