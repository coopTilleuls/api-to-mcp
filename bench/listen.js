import http from 'k6/http';
import { check, sleep } from 'k6';
import { Counter, Trend } from 'k6/metrics';

const BASE_URL = __ENV.BASE_URL || 'http://127.0.0.1:3190';
const LISTENERS = parseInt(__ENV.LISTENERS || '50', 10);
const RATE = parseInt(__ENV.RATE || '20', 10);
const HOST_HEADER = __ENV.HOST_HEADER || 'localhost';
const DURATION = __ENV.DURATION || '60s';

export const listenOpenFailures = new Counter('listen_open_failures');
export const listenStreamSeconds = new Trend('listen_stream_seconds');
export const listenTtfb = new Trend('listen_ttfb_ms', true);
export const listenOpened = new Counter('listen_opened');

export const options = {
  thresholds: {
    'http_req_duration{scenario:calls}': [],
    'http_req_duration{scenario:listeners}': [],
  },
  scenarios: {
    listeners: {
      executor: 'constant-vus',
      exec: 'listen',
      vus: LISTENERS,
      duration: DURATION,
      gracefulStop: '5s',
    },
    calls: {
      executor: 'constant-arrival-rate',
      exec: 'call',
      rate: RATE,
      timeUnit: '1s',
      duration: DURATION,
      preAllocatedVUs: Math.max(10, RATE),
      maxVUs: Math.max(50, RATE * 5),
    },
  },
};

const PROTOCOL_VERSION = '2026-07-28';

function meta() {
  return {
    'io.modelcontextprotocol/protocolVersion': PROTOCOL_VERSION,
    'io.modelcontextprotocol/clientCapabilities': {},
    'io.modelcontextprotocol/clientInfo': { name: 'k6-bench', version: '1.0' },
  };
}

function post(method, id, params, tags, timeout) {
  return http.post(
    `${BASE_URL}/mcp`,
    JSON.stringify({ jsonrpc: '2.0', id, method, params: { ...params, _meta: meta() } }),
    {
      headers: {
        'Content-Type': 'application/json',
        Accept: 'application/json, text/event-stream',
        'Mcp-Protocol-Version': PROTOCOL_VERSION,
        'Mcp-Method': method,
        Host: HOST_HEADER,
      },
      tags,
      timeout,
    },
  );
}

export function listen() {
  const res = post(
    'subscriptions/listen',
    `${__VU}-${__ITER}`,
    { notifications: { toolsListChanged: true } },
    {},
    '120s',
  );

  listenTtfb.add(res.timings.waiting);

  const acknowledged = res.status === 200 && typeof res.body === 'string' && res.body.includes('notifications/subscriptions/acknowledged');
  if (!acknowledged) {
    listenOpenFailures.add(1);
    sleep(1);
  } else {
    listenOpened.add(1);
    listenStreamSeconds.add(res.timings.duration / 1000);
  }
}

export function call() {
  const res = post('tools/list', `call-${__VU}-${__ITER}`, {}, {}, '30s');
  check(res, { 'tools/list 200': (r) => r.status === 200 });
}
