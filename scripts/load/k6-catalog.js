import http from 'k6/http';
import { sleep } from 'k6';

/**
 * FontMarket catalog smoke/capacity scenario (Phase-6 load-test scaffold).
 *
 * Env knobs (defaults suit a 20-VU staging smoke):
 *   BASE_URL  target origin (no trailing slash)
 *   VUS       virtual users
 *   DURATION  scenario duration (e.g. 5m / 15m)
 *
 * The paths are the CI-verified public surfaces; every page here is
 * covered by the fixed-budget seams (ERN-1/ERN-4, RenderPathZeroCallsTest)
 * and the Phase-6 cache-aside namespaces (ADR-0018).
 */
const BASE_URL = __ENV.BASE_URL || 'http://localhost:8080';

export const options = {
    scenarios: {
        catalog_browse: {
            executor: 'ramping-vus',
            startVUs: 0,
            stages: [
                { duration: '30s', target: Number(__ENV.VUS || 20) },
                { duration: __ENV.DURATION || '5m', target: Number(__ENV.VUS || 20) },
                { duration: '30s', target: 0 },
            ],
            gracefulRampDown: '15s',
        },
    },
    thresholds: {
        // Load runbook acceptance gates (LOAD_TESTING.md)
        http_req_failed: ['rate<0.01'],
        http_req_duration: ['p(95)<500'],
    },
};

export default function () {
    // 1. catalog listing (first page, default filters)
    http.get(`${BASE_URL}/catalog/products`);

    sleep(1 + Math.random());

    // 2. a product detail page (any published slug; 404s are a finding,
    //    so the gate rate check keeps it honest)
    http.get(`${BASE_URL}/catalog/products/example-font`);

    sleep(1 + Math.random());

    // 3. search (measured FULLTEXT lane)
    http.get(`${BASE_URL}/search?q=serif`);

    sleep(1 + Math.random());

    // 4. collections index (curated homepage surface)
    http.get(`${BASE_URL}/catalog/collections`);

    sleep(2 + Math.random() * 2);
}
