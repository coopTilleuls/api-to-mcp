# Eval server setup

Copy of `~/hydra-eval` on the eval server (2026-11-28), so a run can be reproduced from the repo. Paths assume that layout: the demo API in `demo/`, this repository in `gateway/`, the OpenRouter key in `openrouter.env` (not tracked).

- `env.sh`: compose commands and eval variables, sourced by every script.
- `setup.sh`: starts the demo and the gateway, builds `hydra-eval-runner`.
- `demo.eval.yaml`, `gateway.compose.eval.yaml` (lives at `gateway/compose.eval.yaml`): compose overrides for the eval ports and the `EVAL_EXTRA_RESOURCES` knob.
- `oc-isolated.sh`: runs each OpenCode call in its own container (`EVAL_OC_IMAGE`), raw output in `raw/`.
- `runner/`: stock OpenCode 1.19.6. `runner-groups/`: the same image with the fork binary as `opencode`. `runner-ts/`: OpenCode 2.6.6 (`@opencode/cli`) for TS and F2.
- `test-*/opencode.json`: the OpenCode project per condition (A `test-hydra-mcp`, B `test-openapi-mcp`, G `test-hydra-groups-mcp`, GS `test-hydra-groups-search-mcp`, TS `test-hydra-toolsearch-mcp`, F2 `test-hydra-flat2-mcp`).
- Run scripts: `grid-g.sh` (G/GS grid), `scaling*.sh`, `overhead.sh` (M6 probe), `rerun-luna.sh`, `gs2.sh` (GS with the list-all fallback), `ts.sh` (TS and F2 grid and scaling against the gateway checkout at b5ee338), `parity-then-g.sh`, `gradecheck.*`.
- `exp3-third-party.sh`: the tier 6 tasks against three third-party APIs already running on the host (`third-party-orders`, `third-party-petstore`, `third-party-spring`). `third-party/reset.sh <producer>` restarts one, seeds it and checks the result (`EVAL_RESET_CMD`), `third-party/<arm>/opencode.json` is the OpenCode project of an arm (MCP server named `<producer>-api`, `EVAL_MCP_SERVER`), and `third-party/gradecheck.sh` grades hand-made tool calls against the live APIs without any model.
- `diag/`: the logging proxy used to capture what OpenCode sends to OpenRouter.

After resizing the demo, scripts run `cache:clear` and `cache:pool:clear cache.app`: docs.jsonld is cached in `cache.app` for 300 s and `cache:clear` keeps app pools.

The fork binary (`runner-groups/opencode`, not tracked) is built from soyuka/opencode `feat/mcp-groups` with bun 1.4.4: `OPENCODE_VERSION=1.19.6 bun run build --single` in `packages/opencode`. Commit 98b19409dd for `gs2.sh`, 0d4e4d11f8 (image `hydra-eval-runner-groups:find-groups-v1`) for the earlier G/GS runs.

Claude Code (draft conditions CF/CTS, 2026-12-23): `env.claude.sh` points at an isolated copy, demo project `hydra-eval-demo-claude` (`demo.claude.yaml`, :18144, network `hydra-eval-claude`) and gateway checkout `gateway-claude` (copy of gateway-b5ee338, `gateway-claude.compose.eval.yaml`, :18220, flat), so Claude runs never share a DB or MCP session dir with an OpenCode batch. `claude-isolated.sh` runs each `claude -p` in `hydra-eval-runner-claude:2.1.357` (`runner-claude/`) with `anthropic.env` (not tracked). `claude-canary.mjs cf|cts` asks for a web fetch, a file read and a shell command; `probe-mcp.sh [url]` lists a gateway's tools.
