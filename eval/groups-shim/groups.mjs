// Port of the OpenCode fork's groups client (packages/opencode/src/mcp/groups.ts at 98b19409dd), "inline" catalog:
// condition G's model-facing load_group, so G-claude differs from G by the client only.

export const EXTENSION = 'io.modelcontextprotocol/groups';
export const LOAD_TOOL = 'load_group';
export const META = { 'io.modelcontextprotocol/clientCapabilities': { extensions: { [EXTENSION]: {} } } };

// Newest first. 2026-07-28 dropped per-connection tool lists, so a client offering it gets the newest one before.
const VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26', '2024-11-05'];

export function negotiateVersion(requested) {
  return VERSIONS.includes(requested) ? requested : VERSIONS[0];
}

const line = (group) => `- ${group.name}: ${group.description ?? group.title ?? ''}`;

export class GroupsView {
  #loaded = new Map();

  constructor(server, groups) {
    this.server = server;
    this.groups = groups;
  }

  cached(name) {
    return this.#loaded.get(name);
  }

  /** @returns {boolean} whether the tool list changed */
  loaded(name, result) {
    if (this.#loaded.has(name)) return false;
    this.#loaded.set(name, result);
    return true;
  }

  catalog() {
    const groups = new Map(this.groups.map(group => [group.name, group]));
    for (const result of this.#loaded.values()) {
      for (const group of result.groups ?? []) if (!groups.has(group.name)) groups.set(group.name, group);
    }
    return [...groups.values()];
  }

  tools(listed) {
    const groups = this.catalog();
    if (0 === groups.length) return listed;
    const tools = new Map(listed.map(tool => [tool.name, tool]));
    for (const result of this.#loaded.values()) {
      for (const tool of result.tools ?? []) if (!tools.has(tool.name)) tools.set(tool.name, tool);
    }
    tools.delete(LOAD_TOOL);
    return [
      ...tools.values(),
      {
        name: LOAD_TOOL,
        description: ["Load a group of this server's tools so they become callable in your next step. Available groups:", ...groups.map(line)].join('\n'),
        inputSchema: { type: 'object', properties: { name: { type: 'string', enum: groups.map(group => group.name) } }, required: ['name'] },
      },
    ];
  }

  // The fork names tools as OpenCode shows them (book-api_post_book); Claude Code shows mcp__book-api__post_book.
  describe(result) {
    const tools = (result.tools ?? []).map(tool => `mcp__${this.server}__${tool.name}`);
    const children = result.groups?.length ? ['Child groups:', ...result.groups.map(line)].join('\n') : undefined;
    const text = [result.instructions?.trim(), `Loaded tools: ${tools.join(', ')}`, children].filter(Boolean);
    return { content: [{ type: 'text', text: text.join('\n\n') }] };
  }
}

/**
 * The fork returns a load only once OpenCode refreshed its tools (await onToolsChanged). Here the refresh is Claude
 * Code listing tools again after list_changed: answering before it lets the next model step run on the old list.
 */
export class Relist {
  #waiting = [];

  constructor(timeoutMs) {
    this.timeoutMs = timeoutMs;
  }

  /** @returns {Promise<boolean>} false when the client did not list again in time */
  next() {
    return new Promise((resolve) => {
      const timer = setTimeout(() => {
        this.#waiting = this.#waiting.filter(w => w !== waiter);
        resolve(false);
      }, this.timeoutMs);
      const waiter = () => { clearTimeout(timer); resolve(true); };
      this.#waiting.push(waiter);
    });
  }

  listed() {
    const waiting = this.#waiting;
    this.#waiting = [];
    for (const waiter of waiting) waiter();
  }
}
