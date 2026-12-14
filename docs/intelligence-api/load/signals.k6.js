// Load check for the Intelligence API gateway, using k6 (https://k6.io). NOT RUN against any environment yet.
//
//   k6 run -e BASE_URL=https://staging.example.test -e TOKEN=<staging service token> -e TENANT=41 -e PRODUCT=g2g \
//          docs/intelligence-api/load/signals.k6.js
//
// Use a STAGING gateway and a staging token only. The token and base URL come from the command line, never from this file.
// What to read in the result: the share of 429 (rate_limited is the limiter working, not a failure), http_req_duration p95, and any
// 5xx (503 engine_unavailable means the usage counters or an engine were unreachable). Set the per-minute limits in
// config/intelligence.php above what the busiest real tenant needs, then re-run.

import http from 'k6/http';
import { check } from 'k6';

export const options = {
  scenarios: {
    ramp: {
      executor: 'ramping-arrival-rate',
      startRate: 5,
      timeUnit: '1s',
      preAllocatedVUs: 50,
      maxVUs: 200,
      stages: [
        { target: 20, duration: '1m' },
        { target: 60, duration: '2m' },
        { target: 0, duration: '30s' },
      ],
    },
  },
  thresholds: {
    // Refusals are expected once a limit is reached; what must never happen is a server error.
    'http_req_failed{expected_response:true}': ['rate<0.01'],
    http_req_duration: ['p(95)<1500'],
  },
};

const BASE_URL = __ENV.BASE_URL;
const TOKEN = __ENV.TOKEN;
const TENANT = __ENV.TENANT;
const PRODUCT = __ENV.PRODUCT || 'g2g';

if (!BASE_URL || !TOKEN || !TENANT) {
  throw new Error('Set BASE_URL, TOKEN and TENANT (see the header of this file).');
}

export default function () {
  const response = http.post(
    `${BASE_URL}/api/intelligence/v1/signals`,
    JSON.stringify({
      tenant_id: String(TENANT),
      product: PRODUCT,
      module: 'load-check',
      user_context: { user_id: 'load-check', role: 'staff', locale: 'en' },
      task_type: 'read_signals',
      input: { limit: 10 },
    }),
    { headers: { 'Content-Type': 'application/json', Authorization: `Bearer ${TOKEN}` } },
  );

  check(response, {
    'answered with the contract (200 or a documented refusal)': (r) => [200, 429, 503].includes(r.status),
    'never a 5xx other than 503': (r) => r.status < 500 || r.status === 503,
    'names its version': (r) => r.headers['X-Intelligence-Api-Version'] === 'v1',
  });
}
