#!/bin/bash
# Each Claude Code run gets its own container, as oc-isolated.sh does for OpenCode: only the (empty) project dir is
# visible, fresh HOME, so no user settings, CLAUDE.md or memory. ENABLE_TOOL_SEARCH comes from the adapter.
name="cc-$$-$RANDOM"
raw="/home/soyuka/hydra-eval/raw/$(date -u +%Y%m%dT%H%M%S)-$name.jsonl"
trap "docker kill $name >/dev/null 2>&1" TERM INT
# Condition CG: the groups shim (eval/groups-shim) runs inside the container as Claude Code's stdio MCP server.
shim=()
[ -n "$EVAL_CLAUDE_GROUPS_SHIM" ] && mkdir -p /home/soyuka/hydra-eval/raw/shim && shim=(
  -v "${EVAL_CLAUDE_SHIM_DIR:-/home/soyuka/hydra-eval/gateway-claude/eval/groups-shim}:/opt/groups-shim:ro"
  -v /home/soyuka/hydra-eval/raw/shim:/opt/shim-log)
docker run --rm --name "$name" --network host -v "$PWD:$PWD" -w "$PWD" \
  --env-file /home/soyuka/hydra-eval/anthropic.env -e NODE_TLS_REJECT_UNAUTHORIZED=0 -e ENABLE_TOOL_SEARCH ${ANTHROPIC_BASE_URL:+-e ANTHROPIC_BASE_URL} "${shim[@]}" \
  ${EVAL_CLAUDE_IMAGE:-hydra-eval-runner-claude:2.1.357} timeout -k 5 ${EVAL_CLAUDE_TIMEOUT:-130} claude "$@" > >(tee "$raw") &
pid=$!
wait $pid; rc=$?
[ $rc -gt 128 ] && { docker kill "$name" >/dev/null 2>&1; wait $pid; }
exit $rc
