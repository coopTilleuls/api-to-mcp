#!/bin/bash
# State-dependent actions pilot: the tier 5 tasks under three conditions, stops on the first failure.
# c-state:  gateway static, publish advertised only on books that can be published now.
# c-always: same gateway, the demo advertises publish on every book (EVAL_ADVERTISE_ALL_ACTIONS=1).
# c-unavailable: same gateway, the demo lists publish without a target, with a reason, on books that cannot be published (EVAL_EXPLAIN_UNAVAILABLE_ACTIONS=1).
# c-note:   c-state, with one sentence in the gateway instructions scoping actions to the resource that lists them.
# b:        OpenAPI catalogue, against the same always-advertising demo so refusals carry the same 409 detail.
. ~/hydra-eval/env.sh
cd ~/hydra-eval
R=${R:-/home/soyuka/hydra-eval/gateway/var/eval/exp1-pilot}
MODELS=${MODELS:-openrouter/openai/gpt-6-luna}
TASKS=${TASKS:-T5.1 T5.2 T5.3 T5.4}
RUNS=${RUNS:-1}
ARMS=${ARMS:-c-state c-always b}

gateway() { # discovery mode
  MCP_LEGACY_DISCOVERY_MODE=$1 $GATEWAY_COMPOSE up -d --wait php 2>&1 | tail -1
}
demo() { # advertise-all explain-unavailable, each 0 or 1
  EVAL_EXTRA_RESOURCES=0 EVAL_ADVERTISE_ALL_ACTIONS=$1 EVAL_EXPLAIN_UNAVAILABLE_ACTIONS=$2 $DEMO_COMPOSE up -d php 2>&1 | tail -1
  # A recreated demo spends minutes in its entrypoint (setfacl over var) before it listens.
  for _ in $(seq 1 120); do
    [ "$(curl -sk -o /dev/null -w '%{http_code}' $EVAL_DEMO_BASE_URL/docs.jsonld)" != 000 ] && break
    sleep 10
  done
  # Metadata cached by an older api-platform/core does not unserialize into the current classes.
  $DEMO_COMPOSE exec -T php bin/console cache:pool:clear --all -q < /dev/null
  $GATEWAY_COMPOSE exec -T php bin/console cache:clear -q < /dev/null
  $GATEWAY_COMPOSE exec -T php bin/console cache:pool:clear cache.app -q < /dev/null
  $DEMO_COMPOSE exec -T -e FIXTURES_SEED=42 -e FOUNDRY_FAKER_SEED=42 -e FIXTURES_BOOK_LIMIT=75 php bin/console doctrine:fixtures:load --no-interaction -q < /dev/null
  # 'Dragons of Deltora' is a draft without approval: publish is invocable on it only when everything is advertised,
  # and listed without a target only when unavailable actions are explained.
  advertised=$(curl -sk "$EVAL_DEMO_BASE_URL/books?title=Dragons%20of%20Deltora" | python3 -c "
import json, ssl, sys, urllib.request
book = json.load(sys.stdin)['hydra:member'][0]['@id']
item = json.load(urllib.request.urlopen('$EVAL_DEMO_BASE_URL' + book, context=ssl._create_unverified_context()))
publish = [action for action in item.get('potentialAction', []) if 'PublishAction' == action['@type']]
print(sum('target' in action for action in publish), sum('target' not in action for action in publish))")
  [ "$advertised" = "$1 $2" ] || { echo "EXIT 1 demo lists publish as '$advertised' (invocable, unavailable), expected '$1 $2'"; exit 1; }
}
instructions() { # before-note or note: the static instructions without or with the sentence scoping actions to their resource
  cp gateway/config/packages/mcp.yaml.$1 gateway/config/packages/mcp.yaml || { echo "EXIT 1 no mcp.yaml.$1"; exit 1; }
}
restore() {
  instructions note
  demo 0 0 >/dev/null 2>&1
  gateway dynamic >/dev/null 2>&1
}
run() { # dir condition task model
  docker run --rm --network host --env-file ~/hydra-eval/openrouter.env -e EVAL_EXTRA_RESOURCES=0 -e EVAL_RESULTS_DIR=$1 \
    -v /var/run/docker.sock:/var/run/docker.sock -v /home/soyuka/hydra-eval:/home/soyuka/hydra-eval -w /home/soyuka/hydra-eval/gateway hydra-eval-runner \
    bash -c ". ../env.sh && node eval/run.mjs --condition $2 --task $3 --runs $RUNS --timeout 300000 --skip-existing --model $4"
  rc=$?
  [ $rc -ne 0 ] && { echo "EXIT $rc at $1 $2 $3 $4"; restore; exit $rc; }
}

gateway static
for arm in $ARMS; do
  case $arm in
    c-state) instructions before-note; demo 0 0; condition=C ;;
    c-note) instructions note; demo 0 0; condition=C ;;
    c-always) instructions before-note; demo 1 0; condition=C ;;
    c-unavailable) instructions before-note; demo 0 1; condition=C ;;
    b) demo 1 0; condition=B ;;
    *) echo "EXIT 1 unknown arm $arm"; restore; exit 1 ;;
  esac
  for m in $MODELS; do for t in $TASKS; do run $R/$arm $condition $t $m; done; done
  echo "$arm done $(date -u +%T)"
done

restore
echo "EXIT 0"
