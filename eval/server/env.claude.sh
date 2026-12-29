# Claude Code eval target, isolated from the OpenCode batch: own demo (project hydra-eval-demo-claude, DB, :18144,
# network hydra-eval-claude) and own gateway checkout (gateway-claude, copy of gateway-b5ee338, flat mode, :18220).
E=/home/soyuka/hydra-eval
export EVAL_DEMO_API_DIR=$E/demo
export EVAL_DEMO_COMPOSE_ARGS="-p hydra-eval-demo-claude -f $E/demo/compose.yaml -f $E/demo/compose.override.yaml -f $E/demo.claude.yaml"
export EVAL_DEMO_BASE_URL=https://localhost:18144
export EVAL_GATEWAY_MCP_URL=https://localhost:18220/mcp
export DEMO_COMPOSE_CLAUDE="env IMAGES_PREFIX=hydra-eval-demo- docker compose $EVAL_DEMO_COMPOSE_ARGS"
export GATEWAY_COMPOSE_CLAUDE="env IMAGES_PREFIX=hydra-eval-gateway- HYDRA_LEGACY_DISCOVERY=flat docker compose -p hydra-eval-gateway-claude -f $E/gateway-claude/compose.yaml -f $E/gateway-claude/compose.override.yaml -f $E/gateway-claude/compose.eval.yaml"
export CLAUDE_BIN=$E/claude-isolated.sh
export EVAL_TEST_CLAUDE_DIR=$E/test-claude-empty
