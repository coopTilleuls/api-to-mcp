import { resolve, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = dirname(fileURLToPath(import.meta.url));

export const PROJECT_ROOT = resolve(__dirname, '..');
const env = process.env;

export const DEMO_API_DIR = env.EVAL_DEMO_API_DIR || '/home/soyuka/forks/demo';
// Extra `docker compose` args for the demo stack (project name, override files) on a shared host.
export const DEMO_COMPOSE_ARGS = env.EVAL_DEMO_COMPOSE_ARGS ? env.EVAL_DEMO_COMPOSE_ARGS.split(' ') : ['-f', `${DEMO_API_DIR}/compose.yaml`];
export const DEMO_BASE_URL = env.EVAL_DEMO_BASE_URL || 'https://localhost';
// When set, the fixtures are reset by POSTing this URL instead of the demo's docker compose command.
export const EVAL_RESET_URL = env.EVAL_RESET_URL || '';
// When set, this shell command resets the fixtures before each run and wins over EVAL_RESET_URL. A non-zero exit stops the batch.
export const EVAL_RESET_CMD = env.EVAL_RESET_CMD || '';
export const GATEWAY_MCP_URL = env.EVAL_GATEWAY_MCP_URL || 'https://localhost:8000/mcp';
export const EVAL_LOG_DIR = resolve(PROJECT_ROOT, 'var/eval');
export const RESULTS_DIR = process.env.EVAL_RESULTS_DIR ?? resolve(PROJECT_ROOT, 'var/eval/results');
export const MCP_CACHE_DIR = resolve(PROJECT_ROOT, 'var/cache/dev/mcp/api_to_mcp');

// Prepended to the task prompt. condition-a.md descends from the SYSTEM_PROMPT.md the March 2026 runs used.
// Before 2026-11-29 the A and G prompts named the tool read_hydra_resource instead of read_api_resource.
export const SYSTEM_PROMPTS = {
  A: resolve(PROJECT_ROOT, 'eval/prompts/condition-a.md'),
  F: resolve(PROJECT_ROOT, 'eval/prompts/condition-f.md'),
  G: resolve(PROJECT_ROOT, 'eval/prompts/condition-g.md'),
  GS: resolve(PROJECT_ROOT, 'eval/prompts/condition-g.md'),
  TS: resolve(PROJECT_ROOT, 'eval/prompts/condition-f.md'),
  F2: resolve(PROJECT_ROOT, 'eval/prompts/condition-f.md'),
  CF: resolve(PROJECT_ROOT, 'eval/prompts/condition-f.md'),
  CTS: resolve(PROJECT_ROOT, 'eval/prompts/condition-f.md'),
  CG: resolve(PROJECT_ROOT, 'eval/prompts/condition-g.md'),
};

// Condition A: Hydra gateway (lazy discovery, 1 tool at init)
export const TEST_HYDRA_DIR = env.EVAL_TEST_HYDRA_DIR || '/home/soyuka/projects/test-hydra-mcp';
// Condition G: Hydra gateway serving MCP groups, OpenCode fork with experimental.mcp_groups (the client must run the fork)
export const TEST_HYDRA_GROUPS_DIR = env.EVAL_TEST_HYDRA_GROUPS_DIR || '/home/soyuka/projects/test-hydra-groups-mcp';
// Condition GS: G with experimental.mcp_groups_catalog "search", groups looked up with find_groups instead of listed in load_group
export const TEST_HYDRA_GROUPS_SEARCH_DIR = env.EVAL_TEST_HYDRA_GROUPS_SEARCH_DIR || '/home/soyuka/projects/test-hydra-groups-search-mcp';
// Condition TS: F on OpenCode 2.x with its native tool search (Code Mode), the model gets execute(code) and calls the MCP tools from a script
export const TEST_HYDRA_TOOLSEARCH_DIR = env.EVAL_TEST_HYDRA_TOOLSEARCH_DIR || '/home/soyuka/projects/test-hydra-toolsearch-mcp';
// Condition F2: F on the same OpenCode 2.x with Code Mode off, the control for client version drift against F
export const TEST_HYDRA_FLAT2_DIR = env.EVAL_TEST_HYDRA_FLAT2_DIR || '/home/soyuka/projects/test-hydra-flat2-mcp';
// Conditions CF/CTS (draft): F through Claude Code, tool search off (CF) or on (CTS). An empty directory, so Claude Code
// finds no CLAUDE.md or project settings; the MCP server comes from --mcp-config (eval/adapters/claude.mjs).
// Condition CG (draft): G through Claude Code, tool search off; book-api is eval/groups-shim, the fork's load_group in front of the gateway.
export const TEST_CLAUDE_DIR = env.EVAL_TEST_CLAUDE_DIR || '/home/soyuka/projects/test-claude-empty';
export const CLAUDE_MODELS = env.EVAL_CLAUDE_MODELS ? env.EVAL_CLAUDE_MODELS.split(',') : ['claude-haiku-5-5'];
// Condition B: OpenAPI static MCP (all tools pre-registered at init)
export const TEST_OPENAPI_DIR = env.EVAL_TEST_OPENAPI_DIR || '/home/soyuka/projects/test-openapi-mcp';

// All models run through OpenCode CLI via OpenRouter; select one with --model=openrouter/openai/gpt-6-luna.
// EVAL_MODELS=a,b,... overrides the list. Sampling and provider pinning are per model in
// eval/opencode/*/opencode.json (provider.openrouter.models, keyed without the `openrouter/` prefix).
export const MODELS = env.EVAL_MODELS ? env.EVAL_MODELS.split(',') : [
  'openrouter/openai/gpt-6-luna',
  'openrouter/google/gemini-3.5-flash-lite',
  'openrouter/deepseek/deepseek-v4.1-flash',
];

// Derive a short slug from a full model ID for filenames/display
export function modelSlug(id) {
  return id.replace(/^github-copilot\//, '');
}

// Gateway NDJSON log prefix (OpenCode identifies as "opencode" to the gateway)
export const GATEWAY_CLIENT_SLUG = 'opencode';
