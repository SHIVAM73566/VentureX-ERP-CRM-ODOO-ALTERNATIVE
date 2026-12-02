// Repeatable smoke/load harness for a staging instance.
// Usage: k6 run --vus 10 --duration 2m tests/load/k6-smoke.js
// Set BASE_URL and an optional bearer token via -e flags. Never hardcode secrets.

import http from 'k6/http';
import { check, sleep } from 'k6';

const BASE_URL = __ENV.BASE_URL || 'http://127.0.0.1:8000';
const TOKEN = __ENV.ACCESS_TOKEN || '';

export const options = {
  stages: [
    { duration: '30s', target: 5 },
    { duration: '1m', target: 20 },
    { duration: '30s', target: 0 },
  ],
  thresholds: {
    http_req_failed: ['rate<0.01'],
    http_req_duration: ['p(95)<1500'],
  },
};

const headers = TOKEN ? { Authorization: `Bearer ${TOKEN}`, Accept: 'application/json' } : { Accept: 'application/json' };

export default function () {
  const health = http.get(`${BASE_URL}/healthz`);
  check(health, { 'liveness 200': (r) => r.status === 200 });

  const ready = http.get(`${BASE_URL}/health`);
  check(ready, { 'readiness 200': (r) => r.status === 200 });

  const api = http.get(`${BASE_URL}/api/ping`, { headers });
  check(api, { 'api request is not a server error': (r) => r.status < 500 });

  sleep(1);
}
