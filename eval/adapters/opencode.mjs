import { spawn } from 'node:child_process';

const DEFAULT_MODEL = 'github-copilot/gpt-5.3-codex';
// The opencode.json of an API that is not the bookshop names its MCP server after it (EVAL_MCP_SERVER).
const MCP_SERVER = process.env.EVAL_MCP_SERVER || 'book-api';

export function parseEvents(stdout) {
  const events = [];
  for (const line of String(stdout ?? '').trim().split('\n').filter(Boolean)) {
    try { events.push(JSON.parse(line)); } catch { /* skip non-JSON */ }
  }
  return events;
}

const isExecute = ev => ev.type === 'tool_use' && ev.part?.tool === 'execute';

export function countExecuteScripts(events) {
  return events.filter(isExecute).length;
}

function scriptCalls(state, mcpServer) {
  const codeModePrefix = `${mcpServer}.`;
  const calls = state.metadata?.metadata?.toolCalls.map(({ tool, input, status, error }) => {
    const call = {
      tool: 'search' === tool ? 'codemode_search' : tool.startsWith(codeModePrefix) ? tool.slice(codeModePrefix.length) : tool,
      input: input ?? {},
      status: status ?? null,
    };
    if (error) call.error = error;
    call.via = 'execute';
    return call;
  });
  // the runtime records every fetch it runs, so one only in the source never ran (the script failed first)
  if (!calls.some(({ tool }) => 'fetch' === tool) && /\bfetch\s*\(/.test(state.input?.code ?? '')) {
    calls.push({ tool: 'fetch', via: 'execute', input: {}, status: 'not_reached' });
  }
  return calls;
}

export function extractClientToolCalls(events, mcpServer = MCP_SERVER) {
  const prefix = `${mcpServer}_`;
  const calls = [];
  for (const ev of events) {
    if (ev.type !== 'tool_use' || !ev.part?.tool) continue;
    const { tool, state = {} } = ev.part;
    if ('execute' === tool && Array.isArray(state.metadata?.metadata?.toolCalls)) {
      calls.push(...scriptCalls(state, mcpServer));
      continue;
    }
    const call = {
      tool: tool.startsWith(prefix) ? tool.slice(prefix.length) : tool,
      input: state.input ?? {},
      status: state.status ?? null,
    };
    if (state.status === 'error') call.error = state.error ?? null;
    calls.push(call);
  }
  return calls;
}

/**
 * Run a single task prompt via OpenCode CLI in headless mode.
 * OpenCode uses the `run` subcommand for non-interactive mode.
 *
 * @param {string} prompt
 * @param {string} systemPrompt
 * @param {object} opts
 * @param {number} opts.timeoutMs
 * @param {string} opts.cwd
 * @param {string} opts.model - Full model ID (e.g. 'github-copilot/claude-sonnet-4.6')
 *
 * JSON format outputs JSONL events with types:
 *   step_start, tool_use, text, step_finish, error
 */
export function runTask(prompt, systemPrompt, { timeoutMs = 120_000, cwd, model } = {}) {
  return new Promise((resolve) => {
    const start = Date.now();

    const fullPrompt = systemPrompt
      ? `[System Instructions]\n${systemPrompt}\n[End System Instructions]\n\n${prompt}`
      : prompt;

    const args = [
      'run', fullPrompt,
      '--model', model || DEFAULT_MODEL,
      '--format', 'json',
    ];

    const env = { ...process.env, NODE_TLS_REJECT_UNAUTHORIZED: '0' };
    const opencodeBin = process.env.OPENCODE_BIN || 'opencode';
    const child = spawn(opencodeBin, args, {
      env,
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
      const durationMs = Date.now() - start;

      let response = '';
      let sessionId = null;
      let usage = null;

      // Parse JSONL events
      const events = parseEvents(stdout);

      // Extract session ID from first event
      for (const ev of events) {
        if (ev.sessionID) { sessionId = ev.sessionID; break; }
      }

      // Extract text responses — type:"text" events contain the assistant's message
      const textParts = events
        .filter(ev => ev.type === 'text' && ev.part?.text)
        .map(ev => ev.part.text);
      response = textParts.join('\n');

      usage = sumUsage(events);

      // Check for error events
      const errorEvent = events.find(ev => ev.type === 'error');
      if (errorEvent && !response) {
        response = errorEvent.error?.data?.message || errorEvent.error?.name || JSON.stringify(errorEvent);
      }

      resolve({
        response,
        sessionId,
        clientToolCalls: extractClientToolCalls(events),
        executeScripts: countExecuteScripts(events),
        usage,
        durationMs,
        exitCode: code ?? 1,
        // The OpenCode wrapper kills the client with `timeout`, which exits 124.
        timedOut: timedOut || 124 === code,
        raw: stdout,
        stderr: stderr.trim(),
      });
    });
  });
}

/**
 * Token usage summed over the steps of a run. A step's prompt is its uncached input plus the cached prefix it read
 * plus the part it wrote to the cache: promptTokens is the context the model was sent, whatever the cache did.
 */
export function sumUsage(events) {
  let input = 0, output = 0, reasoning = 0, cacheRead = 0, cacheWrite = 0;
  const stepPromptTokens = [];
  let cost = null;
  for (const ev of events) {
    if (ev.type === 'step_finish' && ev.part?.tokens) {
      const t = ev.part.tokens;
      stepPromptTokens.push((t.input || 0) + (t.cache?.read || 0) + (t.cache?.write || 0));
      input += t.input || 0;
      output += t.output || 0;
      reasoning += t.reasoning || 0;
      cacheRead += t.cache?.read || 0;
      cacheWrite += t.cache?.write || 0;
      if (typeof ev.part.cost === 'number') cost = (cost ?? 0) + ev.part.cost;
    }
  }
  if (input === 0 && output === 0 && cacheRead === 0 && cacheWrite === 0) return null;

  return {
    inputTokens: input,
    // Includes reasoning, as in results written before reasoningTokens existed.
    outputTokens: output + reasoning,
    reasoningTokens: reasoning,
    totalTokens: input + output + reasoning,
    cacheReadTokens: cacheRead,
    cacheCreationTokens: cacheWrite,
    promptTokens: input + cacheRead + cacheWrite,
    // The first step's prompt is the system prompt, the tool definitions and the user message: the probe measures it.
    stepPromptTokens,
    // USD billed by OpenRouter (OpenCode copies usage.cost into each step), null when no step reported one.
    cost: cost === null ? null : Math.round(cost * 1e9) / 1e9,
  };
}
