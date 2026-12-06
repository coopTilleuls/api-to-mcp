#!/bin/bash
# The tier 6 tasks against three APIs we did not write, source unmodified, same two tools. Stops on the first failure.
# orders:    Spring tut-rest "links", plain HAL: an order carries its cancel and complete links only while IN_PROGRESS.
# petstore:  Swagger Petstore 3, plain JSON, operations derived from its OpenAPI document, so always advertised.
# employees: Spring HATEOAS "affordances", HAL-FORMS templates on every employee, no entry point.
# petstore-catalogue: the petstore tasks through the OpenAPI catalogue (condition B), one tool per operation. Not in the default ARMS.
# TASKS empty runs every tier 6 task of the arm's producer; a task of another producer is skipped.
. ~/hydra-eval/env.sh
cd ~/hydra-eval
export R=${R:-/home/soyuka/hydra-eval/gateway/var/eval/exp3-third-party}
export MODELS=${MODELS:-openrouter/openai/gpt-6-luna openrouter/deepseek/deepseek-v4.1-flash}
export RUNS=${RUNS:-3}
TASKS=${TASKS:-}
ARMS=${ARMS:-orders petstore employees}
TP=/home/soyuka/hydra-eval/gateway/eval/server/third-party

gateway() { # upstream accept openapi-document
  cp gateway/config/packages/mcp.yaml.note gateway/config/packages/mcp.yaml
  EVAL_UPSTREAM=$1 UPSTREAM_ACCEPT=$2 OPENAPI_DOCUMENT_URL=$3 MCP_LEGACY_DISCOVERY_MODE=static $GATEWAY_COMPOSE up -d --wait php 2>&1 | tail -1
  $GATEWAY_COMPOSE exec -T php bin/console cache:clear -q < /dev/null
  $GATEWAY_COMPOSE exec -T php bin/console cache:pool:clear cache.app -q < /dev/null
}
restore() {
  EVAL_UPSTREAM=http://demo-api UPSTREAM_ACCEPT=application/ld+json OPENAPI_DOCUMENT_URL= MCP_LEGACY_DISCOVERY_MODE=dynamic $GATEWAY_COMPOSE up -d --wait php >/dev/null 2>&1
}
stop() { # exit-code where
  echo "EXIT $1 at $2"; restore; exit $1
}
run() { # arm producer condition model task-selection
  docker run --rm --network host --env-file ~/hydra-eval/openrouter.env -e EVAL_EXTRA_RESOURCES=0 -e EVAL_RESULTS_DIR=$R/$1 -e EVAL_OC_TIMEOUT \
    -v /var/run/docker.sock:/var/run/docker.sock -v /home/soyuka/hydra-eval:/home/soyuka/hydra-eval -w /home/soyuka/hydra-eval/gateway hydra-eval-runner \
    bash -c ". ../env.sh && EVAL_TEST_HYDRA_DIR=$TP/$2 EVAL_TEST_OPENAPI_DIR=$TP/petstore-catalogue EVAL_MCP_SERVER=$2-api EVAL_RESET_CMD='$TP/reset.sh $2' node eval/run.mjs --condition $3 --producer $2 $5 --runs $RUNS --timeout 300000 --skip-existing --model $4"
  rc=$?
  [ $rc -ne 0 ] && stop $rc "$1 $5 $4"
}

for arm in $ARMS; do
  condition=C
  case $arm in
    orders) producer=orders; upstream='http://spring-orders:8080 application/hal+json' ;;
    petstore) producer=petstore; upstream='http://petstore:8080 application/json http://petstore:8080/api/v3/openapi.json' ;;
    employees) producer=employees; upstream='http://spring-hal:8080 application/prs.hal-forms+json' ;;
    petstore-catalogue) producer=petstore; upstream=; condition=B ;;
    *) stop 1 "unknown arm $arm" ;;
  esac
  # The gateway reads the OpenAPI document when its cache is cleared: the producer has to answer first.
  $TP/reset.sh $producer || stop 1 "$arm reset"
  [ -n "$upstream" ] && gateway $upstream ''
  for m in $MODELS; do
    if [ -z "$TASKS" ]; then run $arm $producer $condition $m '--tier 6'; else for t in $TASKS; do run $arm $producer $condition $m "--task $t"; done; fi
  done
  echo "$arm done $(date -u +%T)"
done

restore
echo "EXIT 0"
