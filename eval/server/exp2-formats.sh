#!/bin/bash
# Same tasks, same two tools, three formats and two producers. Stops on the first failure.
# hydra:        the API Platform demo, JSON-LD with schema.org potentialAction (state-dependent).
# halforms:     the toy bookshop (eval/toy-api), HAL-FORMS, the publish template only on books that can be published.
# halforms-all: same, the publish template on every book (TOY_ADVERTISE_ALL=1).
# openapi:      the toy bookshop in plain JSON, actions derived from its OpenAPI document, so always advertised.
. ~/hydra-eval/env.sh
cd ~/hydra-eval
export R=${R:-/home/soyuka/hydra-eval/gateway/var/eval/exp2-formats}
export MODELS=${MODELS:-openrouter/openai/gpt-6-luna openrouter/deepseek/deepseek-v4.1-flash}
export TASKS=${TASKS:-T5.1 T5.3 T5.4 T5.5}
export RUNS=${RUNS:-3}
ARMS=${ARMS:-hydra halforms halforms-all openapi}
TOY=http://localhost:18300

toy() { # advertise-all, 0 or 1
  docker rm -f hydra-eval-toy >/dev/null 2>&1
  docker run -d --name hydra-eval-toy --network hydra-eval --network-alias toy-api -p 127.0.0.1:18300:8080 \
    -e TOY_ADVERTISE_ALL=$1 hydra-eval-toy >/dev/null || { echo "EXIT 1 toy did not start"; exit 1; }
  for _ in $(seq 1 30); do
    [ "$(curl -s -o /dev/null -w '%{http_code}' $TOY/__health)" = 200 ] && return
    sleep 1
  done
  echo "EXIT 1 toy not healthy"; exit 1
}
gateway() { # upstream accept openapi-document
  cp gateway/config/packages/mcp.yaml.note gateway/config/packages/mcp.yaml
  EVAL_UPSTREAM=$1 UPSTREAM_ACCEPT=$2 OPENAPI_DOCUMENT_URL=$3 MCP_LEGACY_DISCOVERY_MODE=static $GATEWAY_COMPOSE up -d --wait php 2>&1 | tail -1
  $GATEWAY_COMPOSE exec -T php bin/console cache:clear -q < /dev/null
  $GATEWAY_COMPOSE exec -T php bin/console cache:pool:clear cache.app -q < /dev/null
}
restore() {
  EVAL_UPSTREAM=http://demo-api UPSTREAM_ACCEPT=application/ld+json OPENAPI_DOCUMENT_URL= MCP_LEGACY_DISCOVERY_MODE=dynamic $GATEWAY_COMPOSE up -d --wait php >/dev/null 2>&1
  docker rm -f hydra-eval-toy >/dev/null 2>&1
}
run() { # arm task model
  docker run --rm --network host --env-file ~/hydra-eval/openrouter.env -e EVAL_EXTRA_RESOURCES=0 -e EVAL_RESULTS_DIR=$R/$1 \
    -v /var/run/docker.sock:/var/run/docker.sock -v /home/soyuka/hydra-eval:/home/soyuka/hydra-eval -w /home/soyuka/hydra-eval/gateway hydra-eval-runner \
    bash -c ". ../env.sh && EVAL_DEMO_BASE_URL=$TOY EVAL_RESET_URL=$TOY/__reset node eval/run.mjs --condition C --task $2 --runs $RUNS --timeout 300000 --skip-existing --model $3"
  rc=$?
  [ $rc -ne 0 ] && { echo "EXIT $rc at $1 $2 $3"; restore; exit $rc; }
}

for arm in $ARMS; do
  case $arm in
    hydra)
      # exp1-pilot.sh owns the demo: its c-note arm is the state-dependent Hydra arm with the current instructions.
      restore
      ARMS=c-note R=$R/hydra-run ./exp1-pilot.sh || { echo "EXIT 1 at hydra"; exit 1; }
      echo "hydra done $(date -u +%T)"
      continue ;;
    halforms) toy 0; gateway http://toy-api:8080 'application/prs.hal-forms+json' '' ;;
    halforms-all) toy 1; gateway http://toy-api:8080 'application/prs.hal-forms+json' '' ;;
    openapi) toy 0; gateway http://toy-api:8080 'application/json' http://toy-api:8080/openapi.json ;;
    *) echo "EXIT 1 unknown arm $arm"; restore; exit 1 ;;
  esac
  for m in $MODELS; do for t in $TASKS; do run $arm $t $m; done; done
  echo "$arm done $(date -u +%T)"
done

restore
echo "EXIT 0"
