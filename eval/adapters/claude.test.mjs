import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

import { buildArgs, buildEnv, extractClientToolCalls, parseEvents, runInfo, sumUsage } from './claude.mjs';

const assistant = (id, content, usage = { input_tokens: 0, output_tokens: 0 }) => ({ type: 'assistant', message: { id, role: 'assistant', content, usage } });
const toolUse = (id, name, input = {}) => ({ type: 'tool_use', id, name, input });
const toolResult = (tool_use_id, content, is_error = false) => ({ type: 'user', message: { role: 'user', content: [{ type: 'tool_result', tool_use_id, content, is_error }] } });

const flagValue = (args, flag) => args[args.indexOf(flag) + 1];

test('offers only the book-api MCP server and no built-in tool in the flat condition', () => {
  const args = buildArgs('List books', 'Navigate first.', { model: 'claude-haiku-5-5', mcpUrl: 'https://localhost:18220/mcp', toolSearch: false });

  assert.equal(flagValue(args, '-p'), '[System Instructions]\nNavigate first.\n[End System Instructions]\n\nList books');
  assert.equal(flagValue(args, '--model'), 'claude-haiku-5-5');
  assert.equal(flagValue(args, '--tools'), '');
  assert.ok(args.includes('--strict-mcp-config'));
  assert.deepEqual(JSON.parse(flagValue(args, '--mcp-config')), { mcpServers: { 'book-api': { type: 'http', url: 'https://localhost:18220/mcp' } } });
  assert.equal(flagValue(args, '--setting-sources'), '');
  assert.equal(flagValue(args, '--allowedTools'), 'mcp__book-api');
  assert.equal(flagValue(args, '--permission-mode'), 'dontAsk');
  assert.equal(flagValue(args, '--output-format'), 'stream-json');
  assert.ok(args.includes('--verbose'));
  for (const tool of ['Bash', 'WebFetch', 'WebSearch', 'Read', 'Task', 'Agent', 'ListMcpResourcesTool', 'ReadMcpResourceTool', 'ToolSearch']) {
    assert.ok(flagValue(args, '--disallowedTools').split(',').includes(tool), tool);
  }
  assert.equal(buildEnv({ toolSearch: false }).ENABLE_TOOL_SEARCH, 'false');
});

test('adds only the ToolSearch tool when tool search is on', () => {
  const args = buildArgs('List books', '', { model: 'claude-haiku-5-5', mcpUrl: 'https://localhost:18220/mcp', toolSearch: true });

  assert.equal(flagValue(args, '-p'), 'List books');
  assert.equal(flagValue(args, '--tools'), 'ToolSearch');
  assert.ok(!flagValue(args, '--disallowedTools').split(',').includes('ToolSearch'));
  assert.equal(buildEnv({ toolSearch: true }).ENABLE_TOOL_SEARCH, 'true');
});

test('groups: book-api is the stdio shim in front of the gateway, tool search off', () => {
  const args = buildArgs('List books', '', { model: 'claude-haiku-5-5', mcpUrl: 'https://localhost:18220/mcp', groups: true });

  assert.deepEqual(JSON.parse(flagValue(args, '--mcp-config')), {
    mcpServers: {
      'book-api': {
        type: 'stdio',
        command: 'node',
        args: ['/opt/groups-shim/shim.mjs'],
        env: { SHIM_UPSTREAM: 'https://localhost:18220/mcp', SHIM_SERVER: 'book-api', SHIM_LOG_DIR: '/opt/shim-log', NODE_TLS_REJECT_UNAUTHORIZED: '0' },
      },
    },
  });
  assert.equal(flagValue(args, '--tools'), '');
  assert.ok(flagValue(args, '--disallowedTools').split(',').includes('ToolSearch'));
  assert.equal(buildEnv({ groups: true }).ENABLE_TOOL_SEARCH, 'false');
  assert.equal(buildEnv({ groups: true }).EVAL_CLAUDE_GROUPS_SHIM, '1');
  assert.equal(buildEnv({}).EVAL_CLAUDE_GROUPS_SHIM, '');
});

test('records load_group as a client tool call like the fork does', () => {
  const calls = extractClientToolCalls([
    assistant('m1', [toolUse('t1', 'mcp__book-api__load_group', { name: 'book' })]),
    toolResult('t1', [{ type: 'text', text: 'Loaded tools: mcp__book-api__post_book' }]),
    assistant('m2', [toolUse('t2', 'mcp__book-api__post_book', { book: 'x', condition: 'y' })]),
    toolResult('t2', 'ok'),
  ]);
  assert.deepEqual(calls, [
    { tool: 'load_group', input: { name: 'book' }, status: 'completed' },
    { tool: 'post_book', input: { book: 'x', condition: 'y' }, status: 'completed' },
  ]);
});

test('strips the MCP server prefix, pairs results and keeps each call once', () => {
  const read = toolUse('t1', 'mcp__book-api__read_api_resource', { uri: '/books' });
  const calls = extractClientToolCalls([
    { type: 'system', subtype: 'init' },
    assistant('m1', [{ type: 'text', text: 'Looking' }]),
    assistant('m1', [read]),
    assistant('m1', [read]),
    toolResult('t1', [{ type: 'text', text: '{"@id":"/books"}' }]),
    assistant('m2', [toolUse('t2', 'mcp__book-api__delete_book', { uri: '/books/1' })]),
    toolResult('t2', 'HTTP 404 Not Found', true),
  ]);

  assert.deepEqual(calls, [
    { tool: 'read_api_resource', input: { uri: '/books' }, status: 'completed' },
    { tool: 'delete_book', input: { uri: '/books/1' }, status: 'error', error: 'HTTP 404 Not Found' },
  ]);
});

test('records tool search as tool_search with the tools it loaded', () => {
  const [call] = extractClientToolCalls([
    assistant('m1', [toolUse('t1', 'ToolSearch', { query: 'create book' })]),
    toolResult('t1', [{ type: 'tool_reference', tool_name: 'mcp__book-api__post_book' }, { type: 'tool_reference', tool_name: 'mcp__book-api__search_book' }]),
  ]);

  assert.deepEqual(call, { tool: 'tool_search', input: { query: 'create book' }, status: 'completed', loaded: ['post_book', 'search_book'] });
});

test('flags a built-in or foreign MCP tool', () => {
  const calls = extractClientToolCalls([
    assistant('m1', [toolUse('t1', 'WebFetch', { url: 'https://openlibrary.org' }), toolUse('t2', 'mcp__other__x')]),
    toolResult('t1', 'Permission denied', true),
  ]);

  assert.deepEqual(calls, [
    { tool: 'WebFetch', input: { url: 'https://openlibrary.org' }, status: 'error', error: 'Permission denied', builtIn: true },
    { tool: 'mcp__other__x', input: {}, status: null, builtIn: true },
  ]);
});

test('counts each API call once, cache reads and writes in its prompt, output and cost from the result', () => {
  const u = (input_tokens, cache_creation_input_tokens, cache_read_input_tokens, output_tokens) => ({ input_tokens, cache_creation_input_tokens, cache_read_input_tokens, output_tokens });

  assert.deepEqual(sumUsage([
    assistant('m1', [{ type: 'text', text: 'a' }], u(3, 1462, 0, 10)),
    assistant('m1', [toolUse('t1', 'x')], u(3, 1462, 0, 21)),
    assistant('m2', [{ type: 'text', text: 'b' }], u(2, 83, 1462, 22)),
    { type: 'result', subtype: 'success', total_cost_usd: 0.0123456789, usage: { output_tokens: 501, output_tokens_details: { thinking_tokens: 244 } } },
  ]), {
    inputTokens: 5,
    outputTokens: 501,
    reasoningTokens: 244,
    totalTokens: 506,
    cacheReadTokens: 1462,
    cacheCreationTokens: 1545,
    promptTokens: 3012,
    stepPromptTokens: [1465, 1547],
    cost: 0.012345679,
  });
});

test('falls back to the streamed output tokens without a result', () => {
  const usage = sumUsage([assistant('m1', [], { input_tokens: 1, output_tokens: 7 })]);
  assert.equal(usage.outputTokens, 7);
  assert.equal(usage.cost, null);
});

test('reads the response, status, offered tools and MCP server state', () => {
  const events = parseEvents([
    JSON.stringify({ type: 'system', subtype: 'init', session_id: 's1', model: 'claude-haiku-5-5', tools: ['ToolSearch', 'mcp__book-api__read_api_resource'], mcp_servers: [{ name: 'book-api', status: 'connected' }] }),
    'not json',
    JSON.stringify({ type: 'result', subtype: 'error_max_turns', is_error: true, result: 'partial', session_id: 's1', num_turns: 26 }),
  ].join('\n'));

  assert.deepEqual(runInfo(events), {
    response: 'partial',
    sessionId: 's1',
    status: 'error_max_turns',
    numTurns: 26,
    model: 'claude-haiku-5-5',
    offeredTools: ['ToolSearch', 'mcp__book-api__read_api_resource'],
    mcpServers: [{ name: 'book-api', status: 'connected' }],
  });
});

test('an error result without text leaves the response empty', () => {
  assert.equal(runInfo([{ type: 'result', subtype: 'error_during_execution', is_error: true }]).response, '');
  assert.equal(runInfo([]).status, null);
});

const fixture = name => parseEvents(readFileSync(new URL(`fixtures/${name}`, import.meta.url), 'utf-8'));

test('recorded CF run (2.1.357, Haiku 5.5, T2.1): every MCP tool upfront, no tool search', () => {
  const events = fixture('claude-cf-t2.1.jsonl');
  const info = runInfo(events);

  assert.equal(info.status, 'success');
  assert.ok(info.offeredTools.every(tool => tool.startsWith('mcp__book-api__')));
  assert.deepEqual(extractClientToolCalls(events).map(c => c.tool), ['read_api_resource', 'read_api_resource', 'post_book']);
  assert.deepEqual(sumUsage(events).stepPromptTokens, [6671, 6837, 14605, 15291]);
  assert.equal(sumUsage(events).cost, 0.00197556);
});

test('recorded CTS run (2.1.357, Haiku 5.5, T2.1): tools loaded through ToolSearch', () => {
  const events = fixture('claude-cts-t2.1.jsonl');
  const [search, ...rest] = extractClientToolCalls(events);

  assert.equal(runInfo(events).offeredTools[0], 'ToolSearch');
  assert.deepEqual(search.loaded, ['read_api_resource', 'post_book', 'get_book_collection']);
  assert.deepEqual(rest.map(c => c.tool), ['read_api_resource', 'get_book_collection', 'post_book']);
  assert.deepEqual(sumUsage(events).stepPromptTokens, [5547, 6067, 14006, 14668]);
});
