# Measuring groups against native tool search in Claude Code and Codex

Feasibility notes, 2026-12-22. Nothing run yet. Versions: Claude Code 2.1.352 (docs + local binary), Codex 0.163.0 (source at `rust-v0.163.0`, paths under `codex-rs/`).

## Claude Code

- Tool search is on by default (`ENABLE_TOOL_SEARCH`: unset/`true` defers every MCP tool, `auto[:N]` above 10%/N% of the context, `false` upfront). https://code.claude.com/docs/en/mcp
- It silently turns off when `CLAUDE_CODE_DISABLE_EXPERIMENTAL_BETAS` is set, when `ToolSearch` is denied or missing from `--tools` (use `--tools ToolSearch`), or after a gateway answers 400/422 to `defer_loading` (rest of the conversation loads upfront). Verify every run from the request log.
- Per tool `_meta["anthropic/alwaysLoad"]` or per server `"alwaysLoad"` forces upfront loading.
- `tools/list_changed` is honored with `-p`, but a running turn keeps its tools: tools added mid-turn may appear only as deferred names. Unverified, smoke test first.
- Usage from `--output-format json` (cache read/creation already parsed by `eval/adapters/claude.mjs`). No temperature, adaptive thinking on recent models.
- An API-side proxy rewriting `tools` collides with `tool_reference` pairing and the preserved-thinking check: avoid. https://code.claude.com/docs/en/llm-gateway-protocol

## Codex

- Tool search always on, gated only by `model_info.supports_search_tool` (`core/src/tools/spec_plan.rs:265,391-398`): catalog models (gpt-5.5, gpt-5.6-*, gpt-6-*) only. Unknown slugs (OpenRouter) silently get every tool flat (`models-manager/src/model_info.rs:98,136`) unless forced with `model_catalog_json`.
- Responses wire API only (`model-provider-info/src/lib.rs:100-131`), client-side BM25 search (`tools/src/tool_search.rs:116-129`).
- `tools/list_changed` is only logged (`rmcp-client/src/logging_client_handler.rs:86-88`), the catalog is built once at startup: our dynamic mode (A) cannot run under Codex.
- Usage on `turn.completed`, cumulative per exec (`exec/src/exec_events.rs:50-73`). No temperature.
- `tool_input_schema_max_bytes` (default 5000) may compact schemas.

## Shims

- Claude Code: MCP-side shim, a port of the OpenCode fork's `packages/opencode/src/mcp/groups.ts` as a standalone MCP server (negotiates groups upstream, exposes `load_group` / `find_groups` downstream, emits `list_changed` on load, forwards `tools/call`), with `alwaysLoad` on loaded tools.
- Codex: the MCP shim lists every tool at startup (`omit_tools_from=["deferred"]`) and records loaded groups; a Responses proxy at `model_providers.x.base_url` filters `tools[]` per request to `load_group` + loaded groups.

## Confounds

The groups presentation is ours, not the vendor's; client system prompts are fixed and large, so compare within a client only; no temperature pinning; Codex forces catalog models; first-party billing (Anthropic, OpenAI), not OpenRouter; groups break the prefix cache at each load while tool search keeps deferred tools out of it, so report cache reads and writes separately.
