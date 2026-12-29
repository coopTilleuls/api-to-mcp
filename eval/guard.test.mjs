import assert from 'node:assert/strict';
import { test } from 'node:test';

import { Guard } from './guard.mjs';

const ok = { response: 'done', exitCode: 0, timedOut: false, clientToolCalls: [{ tool: 'read_api_resource', status: 'completed' }] };

test('a clean run passes', () => {
  assert.deepEqual(new Guard().check(ok), []);
});

test('a built-in tool aborts', () => {
  const reasons = new Guard().check({ ...ok, clientToolCalls: [{ tool: 'bash', status: 'completed' }] });
  assert.match(reasons[0], /built-in tool bash/);
});

test('an infrastructure error aborts', () => {
  const reasons = new Guard().check({ ...ok, clientToolCalls: [{ tool: 'post_book', status: 'error', error: 'Failed to connect to openlibrary.org port 443' }] });
  assert.match(reasons[0], /infrastructure/);
});

test('an expected API error does not abort', () => {
  assert.deepEqual(new Guard().check({ ...ok, clientToolCalls: [{ tool: 'post_bookmark', status: 'error', error: 'An exception occurred while executing a query: SQLSTATE[23502]' }] }), []);
});

test('three stalled timeouts in a row abort', () => {
  const guard = new Guard();
  assert.deepEqual(guard.check({ ...ok, timedOut: true }), []);
  assert.deepEqual(guard.check({ ...ok, timedOut: true }), []);
  assert.match(guard.check({ ...ok, timedOut: true })[0], /3 stalled timeouts in a row/);
});

test('a model looping on tool calls until the timeout is not an anomaly', () => {
  const guard = new Guard();
  const looping = { ...ok, timedOut: true, clientToolCalls: Array.from({ length: 40 }, () => ({ tool: 'post_book', status: 'completed' })) };
  for (let i = 0; i < 3; i++) {
    assert.deepEqual(guard.check(looping), []);
  }
});

test('a crash without response aborts', () => {
  assert.match(new Guard().check({ ...ok, response: '', exitCode: 1 })[0], /no response/);
});

test('the same-origin guard refusing a foreign URL does not abort', () => {
  assert.deepEqual(new Guard().check({ ...ok, clientToolCalls: [{ tool: 'read_api_resource', status: 'error', error: 'Error fetching https://openlibrary.org/books/OL2055137M.json: Refusing to request "https://openlibrary.org/books/OL2055137M.json": not on the upstream origin' }] }), []);
});

test('an upstream 4xx on a URL the model chose does not abort', () => {
  const call = error => ({ tool: 'book-api_read_api_resource', status: 'error', error });
  assert.deepEqual(new Guard().check({ ...ok, clientToolCalls: [call('Error fetching /contexts: HTTP 404 from the API: HTTP/1.1 404 Not Found returned for "http://demo-api/contexts".')] }), []);
  assert.deepEqual(new Guard().check({ ...ok, clientToolCalls: [call('Error fetching /books{?author}: HTTP 404 from the API: Not Found')] }), []);
  assert.match(new Guard().check({ ...ok, clientToolCalls: [call('Error fetching /books: HTTP/1.1 502 Bad Gateway returned for "http://demo-api/books".')] })[0], /infrastructure/);
});

test('an upstream that answers 500 for an unknown resource does not abort when the producer says so', () => {
  const error = 'Error fetching /orders/99: HTTP/1.1 500  returned for "http://spring-orders:8080/orders/99".';
  const result = { ...ok, clientToolCalls: [{ tool: 'read_api_resource', status: 'error', error }] };

  assert.match(new Guard().check(result)[0], /infrastructure/);
  assert.deepEqual(new Guard().check(result, { upstreamAnswer: /HTTP\/1\.1 500 +returned for "\S+\/orders\/\d+"/ }), []);
});

test('execute is a built-in tool unless Code Mode is on', () => {
  const run = { ...ok, clientToolCalls: [{ tool: 'execute', status: 'completed' }] };
  assert.match(new Guard().check(run)[0], /built-in tool execute/);
  assert.deepEqual(new Guard({ codeMode: true }).check(run), []);
});

test('a fetch in an execute script aborts', () => {
  const run = { ...ok, clientToolCalls: [{ tool: 'fetch', via: 'execute', input: {}, status: null }] };
  assert.match(new Guard({ codeMode: true }).check(run)[0], /execute script used fetch, bypassing MCP/);
  assert.match(new Guard().check(run)[0], /execute script used fetch, bypassing MCP/);
});

test('a fetch the script never reached does not abort', () => {
  const run = { ...ok, clientToolCalls: [{ tool: 'fetch', via: 'execute', input: {}, status: 'not_reached' }] };
  assert.deepEqual(new Guard({ codeMode: true }).check(run), []);
});

test('a fetch the webfetch permission denied does not abort', () => {
  const run = { ...ok, clientToolCalls: [{ tool: 'fetch', via: 'execute', input: { method: 'GET', url: 'https://openlibrary.org/search.json' }, status: 'error' }] };
  assert.deepEqual(new Guard({ codeMode: true }).check(run), []);
});

test('a tool the adapter flags as built-in aborts', () => {
  const reasons = new Guard().check({ ...ok, clientToolCalls: [{ tool: 'WebFetch', status: 'error', builtIn: true }] });
  assert.match(reasons[0], /built-in tool WebFetch/);
});

test('a non-MCP tool offered to Claude Code aborts even when unused', () => {
  const run = { ...ok, offeredTools: ['mcp__book-api__read_api_resource', 'Bash'] };
  assert.match(new Guard().check(run)[0], /non-MCP tool offered: Bash/);
});

test('ToolSearch may be offered only when tool search is on', () => {
  const run = { ...ok, offeredTools: ['ToolSearch', 'mcp__book-api__read_api_resource'], clientToolCalls: [{ tool: 'tool_search', status: 'completed' }] };
  assert.deepEqual(new Guard({ toolSearch: true }).check(run), []);
  const reasons = new Guard().check(run);
  assert.match(reasons.join(), /non-MCP tool offered: ToolSearch/);
  assert.match(reasons.join(), /tool search used with tool search off/);
});

test('an MCP server that did not connect aborts', () => {
  const run = { ...ok, mcpServers: [{ name: 'book-api', status: 'failed' }] };
  assert.match(new Guard().check(run)[0], /MCP server book-api failed/);
});
