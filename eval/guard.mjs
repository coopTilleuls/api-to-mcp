/**
 * Stops a batch as soon as a run shows a protocol or infrastructure problem: every further run would be paid
 * for and thrown away. Model mistakes (wrong answer, refused task, expected API errors) never trip it.
 */

const BUILT_IN_TOOLS = new Set([
  'apply_patch', 'bash', 'edit', 'execute', 'glob', 'grep', 'list_mcp_resource_templates', 'list_mcp_resources',
  'lsp', 'plan_exit', 'question', 'read', 'read_mcp_resource', 'skill', 'task', 'todowrite', 'webfetch',
  'websearch', 'write',
]);

const INFRASTRUCTURE_ERROR = /could not resolve host|failed to connect|timed out after|connection (reset|refused)|ssl|curl error|maximum execution time|bad gateway|service unavailable|error fetching \S+: (?!HTTP 4\d\d from the API|an error occurred|refusing to request)/i;

const MAX_TIMEOUT_STREAK = 3;

// A model that keeps calling tools until the timeout is a model failure; few calls in the whole budget means a stall.
const STALLED_MAX_TOOL_CALLS = 10;

export class Guard {
  #timeoutStreak = 0;
  #builtInTools;
  #toolSearch;

  constructor({ codeMode = false, toolSearch = false } = {}) {
    this.#builtInTools = codeMode ? new Set([...BUILT_IN_TOOLS].filter(tool => 'execute' !== tool)) : BUILT_IN_TOOLS;
    this.#toolSearch = toolSearch;
  }

  /**
   * @param {{upstreamAnswer?: RegExp}} [producer] errors matching upstreamAnswer are that API's answer to the model's own request
   * @returns {string[]} reasons to stop the batch, empty when the run is fine
   */
  check(result, { upstreamAnswer } = {}) {
    const reasons = [];

    for (const tool of result.offeredTools ?? []) {
      if (!tool.startsWith('mcp__book-api__') && !(this.#toolSearch && 'ToolSearch' === tool)) reasons.push(`non-MCP tool offered: ${tool}`);
    }
    for (const server of result.mcpServers ?? []) {
      if ('connected' !== server.status) reasons.push(`MCP server ${server.name} ${server.status}`);
    }

    for (const call of result.clientToolCalls ?? []) {
      if ('fetch' === call.tool && 'execute' === call.via) {
        // 'error' is the webfetch permission denying it, 'not_reached' a script that failed before it
        if (!['error', 'not_reached'].includes(call.status)) reasons.push('execute script used fetch, bypassing MCP');
      } else if (call.builtIn || this.#builtInTools.has(call.tool)) {
        reasons.push(`built-in tool ${call.tool} was offered and used`);
      }
      if ('tool_search' === call.tool && !this.#toolSearch) reasons.push('tool search used with tool search off');
      if ('error' === call.status && INFRASTRUCTURE_ERROR.test(call.error ?? '') && !upstreamAnswer?.test(call.error)) {
        reasons.push(`infrastructure error on ${call.tool}: ${call.error.slice(0, 200)}`);
      }
    }

    const stalled = result.timedOut && (result.clientToolCalls ?? []).length < STALLED_MAX_TOOL_CALLS;
    this.#timeoutStreak = stalled ? this.#timeoutStreak + 1 : 0;
    if (this.#timeoutStreak >= MAX_TIMEOUT_STREAK) {
      reasons.push(`${MAX_TIMEOUT_STREAK} stalled timeouts in a row`);
    }

    if (!result.timedOut && 0 !== result.exitCode && !result.response) {
      reasons.push(`client exited with ${result.exitCode} and no response`);
    }

    return reasons;
  }
}
