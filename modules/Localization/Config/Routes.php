<?php

declare(strict_types=1);

/**
 * Localization module routes (D06-BUILD-01) — the aggregator include
 * exists for merge-order parity with the other module route files.
 *
 * There is NO HTTP surface in this slice: the operator surface is the
 * CLI (`spark localization:record-rate --by=<operatorUserId>` — the
 * outbox:replay recipe: RBAC-resolved actor, audited, fail-closed),
 * and the storefront locale switcher is staged behind the
 * IDR-activation batch (DEC-023's consumer surfaces — recorded in
 * docs/plans/2027-01-02-d06-localization-mvp-build.md §1, never
 * silently dropped).
 */

/** @var \CodeIgniter\Router\RouteCollection $routes */
