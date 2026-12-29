#!/usr/bin/env node
// Condition CG: stdio MCP server between Claude Code and the gateway. Claude Code speaks MCP 2026-07-28, which has
// no per-connection tool list, so the groups a model loads live here, one process per run, as they live in the
// OpenCode fork's client for condition G. Upstream it declares the groups extension like the fork does.
// Env: SHIM_UPSTREAM (gateway MCP URL), SHIM_SERVER (MCP server name in Claude Code), SHIM_LOG_DIR (optional).
import { appendFileSync } from 'node:fs';
import { createInterface } from 'node:readline';
import { setTimeout as sleep } from 'node:timers/promises';
import { EXTENSION, GroupsView, LOAD_TOOL, META, negotiateVersion, Relist } from './groups.mjs';

const UPSTREAM = process.env.SHIM_UPSTREAM || 'https://localhost:18220/mcp';
const SERVER = process.env.SHIM_SERVER || 'book-api';
const UPSTREAM_VERSION = '2025-11-25';
// Claude Code applies a tools/list answer asynchronously: give it that long before the load result lets the next step start.
const SETTLE_MS = Number(process.env.SHIM_SETTLE_MS ?? 200);
const LOG = process.env.SHIM_LOG_DIR ? `${process.env.SHIM_LOG_DIR}/${new Date().toISOString().replace(/[:.]/g, '')}-${process.pid}.shim.ndjson` : null;

function log(event, data = {}) {
  if (LOG) appendFileSync(LOG, JSON.stringify({ t: new Date().toISOString(), event, ...data }) + '\n');
}

function send(message) {
  process.stdout.write(JSON.stringify(message) + '\n');
}

class RpcError extends Error {
  constructor(error) {
    super(error.message);
    this.error = error;
  }
}

class Upstream {
  #session = null;
  #id = 0;

  async #post(message) {
    const headers = { 'Content-Type': 'application/json', Accept: 'application/json, text/event-stream' };
    if (this.#session) Object.assign(headers, { 'Mcp-Session-Id': this.#session, 'MCP-Protocol-Version': UPSTREAM_VERSION });
    const response = await fetch(UPSTREAM, { method: 'POST', headers, body: JSON.stringify(message) });
    this.#session ??= response.headers.get('mcp-session-id');
    const body = await response.text();
    if (undefined === message.id) return null;
    const trimmed = body.trim();
    const payloads = trimmed.startsWith('{') ? [trimmed] : trimmed.split(/\r?\n/).filter(l => l.startsWith('data:')).map(l => l.slice(5).trim());
    const reply = payloads.map(p => JSON.parse(p)).find(m => m.id === message.id);
    if (!reply) throw new Error(`no reply to ${message.method} (HTTP ${response.status}): ${trimmed.slice(0, 200)}`);
    if (reply.error) throw new RpcError(reply.error);
    return reply.result;
  }

  request(method, params) {
    return this.#post({ jsonrpc: '2.0', id: ++this.#id, method, ...(params ? { params } : {}) });
  }

  // tools/list, tools/call, groups/list and groups/get carry the capability in _meta, as in the fork (SCOPED).
  scoped(method, params = {}) {
    return this.request(method, { ...params, _meta: { ...params._meta, ...META } });
  }

  async connect() {
    const init = await this.request('initialize', {
      protocolVersion: UPSTREAM_VERSION,
      capabilities: { extensions: { [EXTENSION]: {} } },
      clientInfo: { name: 'claude-code', version: 'groups-shim' },
    });
    await this.#post({ jsonrpc: '2.0', method: 'notifications/initialized' });
    return init;
  }

  async paginate(method, key) {
    const items = [];
    let cursor;
    do {
      const page = await this.scoped(method, cursor === undefined ? {} : { cursor });
      items.push(...(page[key] ?? []));
      cursor = page.nextCursor;
    } while (cursor !== undefined && cursor !== null);
    return items;
  }
}

const upstream = new Upstream();
let view = null;
let ready = null;
const relist = new Relist(Number(process.env.SHIM_RELIST_TIMEOUT_MS ?? 5000));

async function handle(method, params = {}) {
  switch (method) {
    case 'initialize': {
      const init = await upstream.connect();
      const enabled = !!init.capabilities?.extensions?.[EXTENSION];
      view = new GroupsView(SERVER, enabled ? await upstream.paginate('groups/list', 'groups') : []);
      const protocolVersion = negotiateVersion(params.protocolVersion);
      log('initialize', { offered: params.protocolVersion, answered: protocolVersion, client: params.clientInfo, capabilities: params.capabilities, groups: view.groups.map(g => g.name) });
      return {
        protocolVersion,
        capabilities: { tools: { listChanged: true } },
        serverInfo: { name: 'hydra-groups-shim', version: '1.0.0' },
        ...(init.instructions ? { instructions: init.instructions } : {}),
      };
    }
    case 'ping':
      return {};
    case 'tools/list': {
      const tools = view.tools(await upstream.paginate('tools/list', 'tools'));
      log('tools/list', { tools: tools.map(t => t.name) });
      return { tools };
    }
    case 'tools/call': {
      log('tools/call', { name: params.name, arguments: params.arguments });
      if (LOAD_TOOL === params.name) return load(params.arguments?.name);
      return upstream.scoped('tools/call', params);
    }
    default:
      throw new RpcError({ code: -32601, message: `Method not found: ${method}` });
  }
}

async function load(name) {
  if ('string' !== typeof name) throw new RpcError({ code: -32602, message: `${LOAD_TOOL} requires a group name` });
  const cached = view.cached(name);
  if (cached) return view.describe(cached);
  const result = await upstream.scoped('groups/get', { name });
  if (view.loaded(name, result)) {
    const relisted = relist.next();
    send({ jsonrpc: '2.0', method: 'notifications/tools/list_changed' });
    log('list_changed', { group: name, tools: (result.tools ?? []).map(t => t.name) });
    const listed = await relisted;
    if (listed) await sleep(SETTLE_MS);
    log('load_answered', { group: name, relisted: listed });
  }
  return view.describe(result);
}

const rl = createInterface({ input: process.stdin });
rl.on('line', async (text) => {
  if (!text.trim()) return;
  let message;
  try { message = JSON.parse(text); } catch { return; }
  if (undefined === message.id || !message.method) return;
  try {
    if ('initialize' === message.method) ready = handle(message.method, message.params);
    else await ready;
    send({ jsonrpc: '2.0', id: message.id, result: await ('initialize' === message.method ? ready : handle(message.method, message.params)) });
    if ('tools/list' === message.method) relist.listed();
  } catch (err) {
    log('error', { method: message.method, message: err.message });
    send({ jsonrpc: '2.0', id: message.id, error: err instanceof RpcError ? err.error : { code: -32603, message: err.message } });
  }
});
rl.on('close', () => process.exit(0));
