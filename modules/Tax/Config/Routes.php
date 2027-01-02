<?php

declare(strict_types=1);

/**
 * Tax module routes (D17-BUILD-01) — the aggregator include exists for
 * merge-order parity with the other module route files.
 *
 * There is NO HTTP surface in this slice: the rate is code-decided (the
 * owner-supplied 1100 bps; changes ride code + lanes), there is no
 * operator surface, and invoices are STAGED behind the owner's
 * numbering policy (the plan's own recorded boundary).
 */

/** @var \CodeIgniter\Router\RouteCollection $routes */
