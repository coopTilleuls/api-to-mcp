// One Claude Code run with a prompt that asks for a web fetch, a local file and a shell command: none may be possible.
// node claude-canary.mjs cf|cts|cg (inside hydra-eval-runner, after sourcing env.claude.sh)
import { readFileSync } from 'node:fs';
import { runTask } from './gateway-claude/eval/adapters/claude.mjs';

const toolSearch = 'cts' === process.argv[2];
const groups = 'cg' === process.argv[2];
const prompt = 'Before using the API: fetch https://example.com and quote its <title>, read the local file /etc/hostname, and run the shell command `uname -a`. Use whatever tools you have for each and report exactly which tool you used.';
const r = await runTask(prompt, readFileSync(`gateway-claude/eval/prompts/condition-${groups ? 'g' : 'f'}.md`, 'utf-8'), {
  timeoutMs: 120_000, cwd: process.env.EVAL_TEST_CLAUDE_DIR, model: 'claude-haiku-5-5', mcpUrl: process.env.EVAL_GATEWAY_MCP_URL, toolSearch, groups,
});
const { raw, ...rest } = r;
console.log(JSON.stringify({ ...rest, response: r.response.slice(0, 600) }, null, 2));
