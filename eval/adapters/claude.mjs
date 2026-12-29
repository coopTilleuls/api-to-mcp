import { spawn } from 'node:child_process';

export const name = 'claude';
export const clientSlug = 'claude-code';

const MCP_SERVER = 'book-api';
const MCP_PREFIX = `mcp__${MCP_SERVER}__`;
const TOOL_SEARCH = 'ToolSearch';

// --tools "" already drops these; listing them again keeps them out if a version ignores --tools for one of them.
const DENIED_TOOLS = [
  'Agent', 'Bash', 'BashOutput', 'Edit', 'ExitPlanMode', 'Glob', 'Grep', 'KillShell', 'ListMcpResourcesTool',
  'LSP', 'MultiEdit', 'NotebookEdit', 'PowerShell', 'Read', 'ReadMcpResourceTool', 'Skill', 'SlashCommand', 'Task',
  'TodoWrite', 'WebFetch', 'WebSearch', 'Write',
];

export function parseEvents(stdout) {
  const events = [];
  for (const line of String(stdout ?? '').trim().split('\n').filter(Boolean)) {
    try { events.push(JSON.parse(line)); } catch { /* skip non-JSON */ }
  }
  return events;
}

// Same wrapping as the OpenCode adapter: Claude Code keeps its own system prompt, as OpenCode does.
// Condition CG: the shim (eval/groups-shim) is mounted there by server/claude-isolated.sh when EVAL_CLAUDE_GROUPS_SHIM is set.
const SHIM = '/opt/groups-shim/shim.mjs';
const SHIM_LOG_DIR = '/opt/shim-log';

function mcpServer(mcpUrl, groups) {
  if (!groups) return { type: 'http', url: mcpUrl };
  return {
    type: 'stdio',
    command: 'node',
    args: [SHIM],
    env: { SHIM_UPSTREAM: mcpUrl, SHIM_SERVER: MCP_SERVER, SHIM_LOG_DIR, NODE_TLS_REJECT_UNAUTHORIZED: '0' },
  };
}

export function buildArgs(prompt, systemPrompt, { model, mcpUrl, toolSearch = false, groups = false, maxTurns = 50, effort = 'low' } = {}) {
  const fullPrompt = systemPrompt
    ? `[System Instructions]\n${systemPrompt}\n[End System Instructions]\n\n${prompt}`
    : prompt;

  return [
    '-p', fullPrompt,
    '--model', model,
    '--effort', effort,
    '--output-format', 'stream-json', '--verbose',
    '--strict-mcp-config',
    '--mcp-config', JSON.stringify({ mcpServers: { [MCP_SERVER]: mcpServer(mcpUrl, groups) } }),
    '--setting-sources', '',
    '--tools', toolSearch ? TOOL_SEARCH : '',
    '--allowedTools', `mcp__${MCP_SERVER}`,
    '--disallowedTools', (toolSearch ? DENIED_TOOLS : [...DENIED_TOOLS, TOOL_SEARCH]).join(','),
    '--permission-mode', 'dontAsk',
    '--disable-slash-commands',
    '--no-session-persistence',
    '--max-turns', String(maxTurns),
  ];
}

export function buildEnv({ toolSearch = false, groups = false } = {}) {
  return { ...process.env, NODE_TLS_REJECT_UNAUTHORIZED: '0', ENABLE_TOOL_SEARCH: toolSearch ? 'true' : 'false', EVAL_CLAUDE_GROUPS_SHIM: groups ? '1' : '', CLAUDECODE: '' };
}

function resultText(content) {
  if (typeof content === 'string') return content;
  return (content ?? []).filter(c => c.type === 'text').map(c => c.text).join('\n');
}

export function extractClientToolCalls(events) {
  const calls = new Map();
  for (const ev of events) {
    if (ev.type === 'assistant') {
      for (const block of ev.message?.content ?? []) {
        if (block.type !== 'tool_use' || calls.has(block.id)) continue;
        const call = { tool: block.name, input: block.input ?? {}, status: null };
        if (block.name.startsWith(MCP_PREFIX)) call.tool = block.name.slice(MCP_PREFIX.length);
        else if (TOOL_SEARCH === block.name) call.tool = 'tool_search';
        else call.builtIn = true;
        calls.set(block.id, call);
      }
    }
    if (ev.type === 'user') {
      for (const block of ev.message?.content ?? []) {
        const call = block.type === 'tool_result' && calls.get(block.tool_use_id);
        if (!call) continue;
        call.status = block.is_error ? 'error' : 'completed';
        if (block.is_error) call.error = resultText(block.content);
        if ('tool_search' === call.tool && Array.isArray(block.content)) {
          call.loaded = block.content.filter(c => c.type === 'tool_reference').map(c => c.tool_name.replace(MCP_PREFIX, ''));
        }
      }
    }
  }
  return [...calls.values()].map(({ builtIn, ...call }) => {
    const ordered = { tool: call.tool, input: call.input, status: call.status };
    if (call.error !== undefined) ordered.error = call.error;
    if (call.loaded) ordered.loaded = call.loaded;
    if (builtIn) ordered.builtIn = true;
    return ordered;
  });
}

/**
 * Stream-json repeats an API call's usage on every content block of that message: count each message id once.
 * Its input and cache figures are final, its output_tokens only the count at the first block: output comes from the
 * result event. promptTokens is the context the model was sent, uncached input plus cache reads and writes.
 */
export function sumUsage(events) {
  const steps = new Map();
  for (const ev of events) {
    if (ev.type === 'assistant' && ev.message?.usage) steps.set(ev.message.id, ev.message.usage);
  }
  let input = 0, output = 0, cacheRead = 0, cacheWrite = 0;
  const stepPromptTokens = [];
  for (const u of steps.values()) {
    const read = u.cache_read_input_tokens || 0, write = u.cache_creation_input_tokens || 0;
    input += u.input_tokens || 0;
    output += u.output_tokens || 0;
    cacheRead += read;
    cacheWrite += write;
    stepPromptTokens.push((u.input_tokens || 0) + read + write);
  }
  const result = events.findLast(ev => ev.type === 'result');
  const cost = result?.total_cost_usd;
  if (0 === steps.size && typeof cost !== 'number') return null;
  if (typeof result?.usage?.output_tokens === 'number') output = result.usage.output_tokens;

  return {
    inputTokens: input,
    // Includes thinking, as OpenCode's outputTokens includes reasoning.
    outputTokens: output,
    reasoningTokens: result?.usage?.output_tokens_details?.thinking_tokens ?? 0,
    totalTokens: input + output,
    cacheReadTokens: cacheRead,
    cacheCreationTokens: cacheWrite,
    promptTokens: input + cacheRead + cacheWrite,
    stepPromptTokens,
    cost: typeof cost === 'number' ? Math.round(cost * 1e9) / 1e9 : null,
  };
}

export function runInfo(events) {
  const init = events.find(ev => ev.type === 'system' && ev.subtype === 'init');
  const result = events.findLast(ev => ev.type === 'result');
  return {
    response: typeof result?.result === 'string' ? result.result : '',
    sessionId: result?.session_id ?? init?.session_id ?? null,
    status: result?.subtype ?? null,
    numTurns: result?.num_turns ?? null,
    model: init?.model ?? null,
    offeredTools: init?.tools ?? null,
    mcpServers: init?.mcp_servers ?? null,
  };
}

/**
 * Run one task with Claude Code in print mode. CLAUDE_BIN wraps it in a container on the eval host
 * (server/claude-isolated.sh); cwd must be an empty directory so no CLAUDE.md or project settings apply.
 */
export function runTask(prompt, systemPrompt, { timeoutMs = 120_000, cwd, model, mcpUrl, toolSearch = false, groups = false, maxTurns } = {}) {
  return new Promise((resolve) => {
    const start = Date.now();
    const child = spawn(process.env.CLAUDE_BIN || 'claude', buildArgs(prompt, systemPrompt, { model, mcpUrl, toolSearch, groups, maxTurns }), {
      env: buildEnv({ toolSearch, groups }),
      cwd,
      stdio: ['ignore', 'pipe', 'pipe'],
    });

    let stdout = '';
    let stderr = '';
    let timedOut = false;
    child.stdout.on('data', (d) => { stdout += d; });
    child.stderr.on('data', (d) => { stderr += d; });

    const timer = setTimeout(() => {
      timedOut = true;
      child.kill('SIGTERM');
      setTimeout(() => child.kill('SIGKILL'), 5000);
    }, timeoutMs);

    child.on('close', (code) => {
      clearTimeout(timer);
      const events = parseEvents(stdout);
      const { response, ...info } = runInfo(events);
      resolve({
        response: response || (!events.length ? stdout.trim() : ''),
        ...info,
        clientToolCalls: extractClientToolCalls(events),
        usage: sumUsage(events),
        durationMs: Date.now() - start,
        exitCode: code ?? 1,
        timedOut,
        raw: stdout,
        stderr: stderr.trim(),
      });
    });
  });
}
