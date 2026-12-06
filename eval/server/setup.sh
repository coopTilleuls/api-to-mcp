set -e
. ~/hydra-eval/env.sh
$DEMO_COMPOSE up -d --build --wait
MCP_LEGACY_DISCOVERY_MODE=dynamic $GATEWAY_COMPOSE up -d --build --wait
docker build -t hydra-eval-runner ~/hydra-eval/runner
echo SETUP_DONE
