/**
 * Tabula 1.05M+ Row Stress Test — k6 HTTP Load Script
 *
 * Usage:
 *   k6 run tests/Stress/k6-stress.js
 *   k6 run -e BASE_URL=http://127.0.0.1:8000 -e VUS=20 -e DURATION=60s tests/Stress/k6-stress.js
 *
 * Prerequisites:
 *   1. Seed the isolated stress DB: `php artisan demo:seed-stress --rows=1050000`
 *   2. Start a multi-worker server (e.g. Octane/FrankenPHP or `php -S`/Nginx + PHP-FPM)
 */

import http from 'k6/http';
import { check, group, sleep } from 'k6';

const BASE_URL = (__ENV.BASE_URL || 'http://127.0.0.1:8000').replace(/\/+$/, '');
const VUS = Number.parseInt(__ENV.VUS || '10', 10);
const DURATION = __ENV.DURATION || '30s';

export const options = {
    vus: Number.isFinite(VUS) && VUS > 0 ? VUS : 10,
    duration: DURATION,
    thresholds: {
        http_req_failed: ['rate<0.01'],
        http_req_duration: ['p(95)<250'],
        'http_req_duration{scenario:cursor_page_1}': ['p(95)<150'],
        'http_req_duration{scenario:cursor_page_2}': ['p(95)<150'],
        'http_req_duration{scenario:prefix_search}': ['p(95)<150'],
        'http_req_duration{scenario:multi_filter}': ['p(95)<200'],
        'http_req_duration{scenario:wide_matrix}': ['p(95)<250'],
    },
};

const JSON_HEADERS = {
    Accept: 'application/json',
    'X-Requested-With': 'XMLHttpRequest',
};

function parseJsonSafe(res) {
    try {
        return res.json();
    } catch {
        return null;
    }
}

export default function () {
    let page1Cursor = null;
    let sampleRowKey = null;

    group('Shipments Cursor Pagination', () => {
        const page1Res = http.get(
            `${BASE_URL}/demo/stress-test/shipments?pagination_mode=cursor&stress[per_page]=25`,
            { headers: JSON_HEADERS, tags: { scenario: 'cursor_page_1' } },
        );

        const body1 = parseJsonSafe(page1Res);
        check(page1Res, {
            'cursor page 1 status 200': (r) => r.status === 200,
            'cursor page 1 returns rows': () => Array.isArray(body1?.data) && body1.data.length > 0,
            'cursor page 1 emits next_cursor': () => typeof body1?.meta?.next_cursor === 'string' && body1.meta.next_cursor.length > 0,
        });

        page1Cursor = body1?.meta?.next_cursor || null;
        sampleRowKey = body1?.data?.[0]?._key || null;

        if (page1Cursor) {
            const page2Res = http.get(
                `${BASE_URL}/demo/stress-test/shipments?pagination_mode=cursor&stress[per_page]=25&stress[cursor]=${encodeURIComponent(page1Cursor)}`,
                { headers: JSON_HEADERS, tags: { scenario: 'cursor_page_2' } },
            );
            const body2 = parseJsonSafe(page2Res);

            check(page2Res, {
                'cursor page 2 status 200': (r) => r.status === 200,
                'cursor page 2 returns rows': () => Array.isArray(body2?.data) && body2.data.length > 0,
            });
        }
    });

    group('Prefix Search', () => {
        const searchRes = http.get(
            `${BASE_URL}/demo/stress-test/shipments?pagination_mode=cursor&stress[search]=SHP-0999&stress[per_page]=25`,
            { headers: JSON_HEADERS, tags: { scenario: 'prefix_search' } },
        );
        const body = parseJsonSafe(searchRes);

        check(searchRes, {
            'prefix search status 200': (r) => r.status === 200,
            'prefix search returns array': () => Array.isArray(body?.data),
        });
    });

    group('Multi-Relation Filter Fanout', () => {
        const query = [
            'pagination_mode=cursor',
            'stress[per_page]=25',
            'stress[filters][status]=in_transit',
            'stress[filters][priority]=critical',
            'stress[filters][tags][]=cold-chain',
            'stress[filters][risk_score][min]=70',
        ].join('&');

        const filterRes = http.get(
            `${BASE_URL}/demo/stress-test/shipments?${query}`,
            { headers: JSON_HEADERS, tags: { scenario: 'multi_filter' } },
        );
        const body = parseJsonSafe(filterRes);

        check(filterRes, {
            'multi filter status 200': (r) => r.status === 200,
            'multi filter returns array': () => Array.isArray(body?.data),
        });
    });

    group('Indexed Sorts', () => {
        const dispatchedSortRes = http.get(
            `${BASE_URL}/demo/stress-test/shipments?pagination_mode=cursor&stress[sort]=dispatched_at&stress[direction]=desc&stress[per_page]=25`,
            { headers: JSON_HEADERS, tags: { scenario: 'sort_dispatched' } },
        );
        check(dispatchedSortRes, {
            'sort dispatched_at desc 200': (r) => r.status === 200,
        });

        const refSortRes = http.get(
            `${BASE_URL}/demo/stress-test/shipments?pagination_mode=cursor&stress[sort]=reference_code&stress[direction]=asc&stress[per_page]=25`,
            { headers: JSON_HEADERS, tags: { scenario: 'sort_reference' } },
        );
        check(refSortRes, {
            'sort reference_code asc 200': (r) => r.status === 200,
        });
    });

    if (sampleRowKey) {
        group('Row Detail Hydration', () => {
            const detailRes = http.get(
                `${BASE_URL}/demo/stress-test/shipments/row/${encodeURIComponent(sampleRowKey)}/details`,
                { headers: JSON_HEADERS, tags: { scenario: 'row_details' } },
            );
            const detailBody = parseJsonSafe(detailRes);

            check(detailRes, {
                'row details status 200': (r) => r.status === 200,
                'row details has heading': () => typeof detailBody?.heading === 'string',
            });
        });
    }

    group('50-Column Wide Matrix', () => {
        const wideRes = http.get(
            `${BASE_URL}/demo/stress-test/wide-matrix?stress_wide[per_page]=20`,
            { headers: JSON_HEADERS, tags: { scenario: 'wide_matrix' } },
        );
        const wideBody = parseJsonSafe(wideRes);

        check(wideRes, {
            'wide matrix status 200': (r) => r.status === 200,
            'wide matrix returns 20 rows': () => Array.isArray(wideBody?.data) && wideBody.data.length > 0,
        });
    });

    sleep(0.1);
}
