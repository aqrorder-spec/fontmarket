<?php

declare(strict_types=1);

namespace Common\Filter;

use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;
use Common\Authorization\ActorContextFactory;
use Common\Log\CorrelationId;

/**
 * Builds the request-scoped ActorContext (with permission snapshot) and
 * binds the correlation id exactly once per request (PRD §27.5, RBAC-REQ-01).
 */
final class ActorContextFilter implements FilterInterface
{
    /** @param RequestInterface $request @param array|null $arguments */
    public function before(RequestInterface $request, $arguments = null)
    {
        CorrelationId::clear();

        // Build once; use cases consume it via service('actorContext').
        ActorContextFactory::build();

        if ($request instanceof \CodeIgniter\HTTP\IncomingRequest) {
            $request->setHeader('X-Request-Id', CorrelationId::current());
        }

        return null;
    }

    /** @param RequestInterface $request @param ResponseInterface $response @param array|null $arguments */
    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        return $response;
    }
}
