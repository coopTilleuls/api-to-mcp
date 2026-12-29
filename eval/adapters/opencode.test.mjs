import assert from 'node:assert/strict';
import { test } from 'node:test';

import { countExecuteScripts, extractClientToolCalls, parseEvents, sumUsage } from './opencode.mjs';

const toolUse = (tool, state) => ({ type: 'tool_use', sessionID: 'ses_1', part: { type: 'tool', tool, callID: 'c', state } });

test('strips the MCP server prefix and keeps input and status', () => {
  const calls = extractClientToolCalls([
    toolUse('book-api_read_api_resource', { status: 'completed', input: { uri: '/books' }, output: 'big' }),
    toolUse('bash', { status: 'completed', input: { command: 'ls' } }),
  ]);

  assert.deepEqual(calls, [
    { tool: 'read_api_resource', input: { uri: '/books' }, status: 'completed' },
    { tool: 'bash', input: { command: 'ls' }, status: 'completed' },
  ]);
});

test('strips the prefix of the MCP server it is told about', () => {
  const events = [toolUse('orders-api_read_api_resource', { status: 'completed', input: { uri: '/orders' } })];

  assert.equal(extractClientToolCalls(events)[0].tool, 'orders-api_read_api_resource');
  assert.equal(extractClientToolCalls(events, 'orders-api')[0].tool, 'read_api_resource');
});

test('records the error text when a call fails', () => {
  const [call] = extractClientToolCalls([
    toolUse('book-api_delete_book', { status: 'error', input: { id: 1 }, error: 'HTTP 404' }),
  ]);

  assert.deepEqual(call, { tool: 'delete_book', input: { id: 1 }, status: 'error', error: 'HTTP 404' });
});

test('ignores non-tool events and non-JSON lines', () => {
  const events = parseEvents([
    '{"type":"step_start","sessionID":"ses_1"}',
    'not json',
    JSON.stringify(toolUse('book-api_get_book', { status: 'completed', input: {} })),
    '{"type":"text","part":{"text":"hi"}}',
    '{"type":"step_finish","part":{"tokens":{}}}',
  ].join('\n'));

  assert.deepEqual(extractClientToolCalls(events).map(c => c.tool), ['get_book']);
});

test('counts cache writes in the prompt tokens of each step', () => {
  const step = (input, output, reasoning, write, read) => ({ type: 'step_finish', part: { tokens: { input, output, reasoning, cache: { write, read } } } });

  assert.deepEqual(sumUsage([step(3, 21, 0, 1462, 0), step(3, 22, 0, 83, 1462), { type: 'text' }]), {
    inputTokens: 6,
    outputTokens: 43,
    reasoningTokens: 0,
    totalTokens: 49,
    cacheReadTokens: 1462,
    cacheCreationTokens: 1545,
    promptTokens: 3013,
    stepPromptTokens: [1465, 1548],
    cost: null,
  });
});

test('sums the cost OpenRouter bills for each step', () => {
  const step = cost => ({ type: 'step_finish', part: { tokens: { input: 1, output: 1, reasoning: 0, cache: { write: 0, read: 0 } }, cost } });

  assert.equal(sumUsage([step(0.000260675), step(0.0001)]).cost, 0.000360675);
});

const execute = (code, toolCalls) => toolUse('execute', { status: 'completed', input: { code }, metadata: { metadata: toolCalls === undefined ? {} : { toolCalls } } });

test('expands a Code Mode execute call into the MCP calls of its script', () => {
  const calls = extractClientToolCalls([
    execute('await search({namespace:"book-api"})', [
      { tool: 'search', status: 'completed', input: { namespace: 'book-api' } },
      { tool: 'book-api.read_api_resource', status: 'completed', input: { uri: '/books' } },
      { tool: 'book-api.post_book', status: 'error', error: 'HTTP 422' },
    ]),
  ]);

  assert.deepEqual(calls, [
    { tool: 'codemode_search', input: { namespace: 'book-api' }, status: 'completed', via: 'execute' },
    { tool: 'read_api_resource', input: { uri: '/books' }, status: 'completed', via: 'execute' },
    { tool: 'post_book', input: {}, status: 'error', error: 'HTTP 422', via: 'execute' },
  ]);
});

test('does not add a scanned fetch when the runtime recorded it', () => {
  const recorded = { tool: 'fetch', status: 'error', input: { method: 'GET', url: 'https://x' } };
  const calls = extractClientToolCalls([execute('const r = await fetch("https://x")', [recorded])]);

  assert.deepEqual(calls, [{ tool: 'fetch', via: 'execute', input: { method: 'GET', url: 'https://x' }, status: 'error' }]);
});

test('records a fetch in an execute script', () => {
  const calls = extractClientToolCalls([execute('const r = await fetch("https://x")', [])]);

  assert.deepEqual(calls, [{ tool: 'fetch', via: 'execute', input: {}, status: 'not_reached' }]);
});

test('keeps the plain execute call when the script made no nested call list', () => {
  const calls = extractClientToolCalls([execute('1+1')]);

  assert.deepEqual(calls, [{ tool: 'execute', input: { code: '1+1' }, status: 'completed' }]);
});

test('counts execute scripts', () => {
  assert.equal(countExecuteScripts([execute('a', []), toolUse('book-api_get_book', { status: 'completed' }), execute('b')]), 2);
});
