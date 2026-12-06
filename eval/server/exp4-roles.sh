#!/bin/bash
# The tier 7 tasks: an action offered to one role only, the caller's credential mapped by the gateway. Stops on the first failure.
# admin:       caller with the administrator's token. withdraw is listed on published books.
# user:        caller with a user's token. withdraw is listed nowhere; publish still is, on books that can be published.
# user-always: same caller, the demo lists every action on every book (EVAL_ADVERTISE_ALL_ACTIONS=1) and answers 403.
# user-explained: same caller, the demo lists withdraw without a target, with its reason (EVAL_EXPLAIN_UNAVAILABLE_ACTIONS=1).
# user-delete-gated: the user arm on a demo that answers 403 to a DELETE from anyone but an administrator (EVAL_GATE_DELETE=1). Not in the default arms.
# user-explained-gated: user-explained with DELETE gated by role as well. Not in the default arms.
# admin-halforms, user-halforms, user-halforms-open: the gateway asks the demo for HAL-FORMS. The demo turns every write operation into a
#              template (EVAL_OPERATIONS_AS_ACTIONS=1), so an item lists what this caller may do to it and nothing else. DELETE is gated
#              by role except in user-halforms-open. Needs a core with the halforms format in the demo's vendor. Not in the default arms.
. ~/hydra-eval/env.sh
. ~/hydra-eval/auth.env
cd ~/hydra-eval
R=${R:-/home/soyuka/hydra-eval/gateway/var/eval/exp4-roles}
MODELS=${MODELS:-openrouter/openai/gpt-6-luna openrouter/deepseek/deepseek-v4.1-flash}
RUNS=${RUNS:-3}
ARMS=${ARMS:-admin user user-always user-explained}
export UPSTREAM_CREDENTIALS="{\"$EVAL_ADMIN_GATEWAY_TOKEN\":\"Bearer $EVAL_ADMIN_UPSTREAM_TOKEN\",\"$EVAL_USER_GATEWAY_TOKEN\":\"Bearer $EVAL_USER_UPSTREAM_TOKEN\"}"
entry() { echo "\"$1\":{\"email\":\"$2@example.com\",\"firstName\":\"$2\",\"lastName\":\"Eval\",\"roles\":[\"$3\"]}"; }
export EVAL_AUTH_TOKENS="{$(entry $EVAL_ADMIN_UPSTREAM_TOKEN admin ROLE_ADMIN),$(entry $EVAL_USER_UPSTREAM_TOKEN user ROLE_USER)}"

demo() { # advertise-all explain-unavailable gate-delete operations-as-actions, each 0 or 1
  EVAL_EXTRA_RESOURCES=0 EVAL_ADVERTISE_ALL_ACTIONS=$1 EVAL_EXPLAIN_UNAVAILABLE_ACTIONS=$2 EVAL_GATE_DELETE=${3:-0} EVAL_OPERATIONS_AS_ACTIONS=${4:-0} $DEMO_COMPOSE up -d php 2>&1 | tail -1
  for _ in $(seq 1 120); do
    [ "$(curl -sk -o /dev/null -w '%{http_code}' $EVAL_DEMO_BASE_URL/docs.jsonld)" != 000 ] && break
    sleep 10
  done
  $DEMO_COMPOSE exec -T php bin/console cache:pool:clear --all -q < /dev/null
  $GATEWAY_COMPOSE exec -T php bin/console cache:clear -q < /dev/null
  $GATEWAY_COMPOSE exec -T php bin/console cache:pool:clear cache.app -q < /dev/null
  $DEMO_COMPOSE exec -T -e FIXTURES_SEED=42 -e FOUNDRY_FAKER_SEED=42 -e FIXTURES_BOOK_LIMIT=75 php bin/console doctrine:fixtures:load --no-interaction -q < /dev/null
  # 'Lost Fortress of Light' is published: an administrator can invoke withdraw, a user only when everything is advertised,
  # and a user sees it without a target only when unavailable actions are explained.
  offered=$(for token in $EVAL_ADMIN_UPSTREAM_TOKEN $EVAL_USER_UPSTREAM_TOKEN; do
    curl -sk "$EVAL_DEMO_BASE_URL/books?title=Lost%20Fortress%20of%20Light" | python3 -c "
import json, ssl, sys, urllib.request
book = json.load(sys.stdin)['hydra:member'][0]['@id']
request = urllib.request.Request('$EVAL_DEMO_BASE_URL' + book, headers={'Authorization': 'Bearer $token'})
item = json.load(urllib.request.urlopen(request, context=ssl._create_unverified_context()))
withdraw = [action for action in item.get('potentialAction', []) if 'WithdrawAction' == action['@type']]
print(sum('target' in action for action in withdraw), sum('target' not in action for action in withdraw))"
  done | tr '\n' ' ')
  [ "$offered" = "1 0 $1 $2 " ] || { echo "EXIT 1 demo lists withdraw as '$offered' (admin then user: invocable, unavailable), expected '1 0 $1 $2'"; restore; exit 1; }
  # With the gate on, a user's DELETE of a real book is refused (and so deletes nothing). Not checked with the gate off: it would delete.
  if [ "${3:-0}" = 1 ]; then
    book=$(curl -sk "$EVAL_DEMO_BASE_URL/books?title=Lost%20Fortress%20of%20Light" | python3 -c "import json, sys; print(json.load(sys.stdin)['hydra:member'][0]['@id'])")
    gate=$(curl -sk -o /dev/null -w '%{http_code}' -X DELETE -H "Authorization: Bearer $EVAL_USER_UPSTREAM_TOKEN" "$EVAL_DEMO_BASE_URL$book")
    [ "$gate" = 403 ] || { echo "EXIT 1 a user's DELETE answers $gate with the gate on"; restore; exit 1; }
  fi
}
restore() {
  unset UPSTREAM_CREDENTIALS EVAL_AUTH_TOKENS
  cp gateway/config/packages/mcp.yaml.note gateway/config/packages/mcp.yaml
  EVAL_EXTRA_RESOURCES=0 EVAL_ADVERTISE_ALL_ACTIONS=0 EVAL_EXPLAIN_UNAVAILABLE_ACTIONS=0 EVAL_GATE_DELETE=0 EVAL_OPERATIONS_AS_ACTIONS=0 $DEMO_COMPOSE up -d php >/dev/null 2>&1
  MCP_LEGACY_DISCOVERY_MODE=dynamic $GATEWAY_COMPOSE up -d --wait php >/dev/null 2>&1
}
run() { # arm caller-token task model
  docker run --rm --network host --env-file ~/hydra-eval/openrouter.env -e EVAL_EXTRA_RESOURCES=0 -e EVAL_RESULTS_DIR=$R/$1 -e EVAL_CALLER_TOKEN=$2 \
    -v /var/run/docker.sock:/var/run/docker.sock -v /home/soyuka/hydra-eval:/home/soyuka/hydra-eval -w /home/soyuka/hydra-eval/gateway hydra-eval-runner \
    bash -c ". ../env.sh && EVAL_TEST_HYDRA_DIR=/home/soyuka/hydra-eval/test-hydra-mcp-caller node eval/run.mjs --condition C --task $3 --runs $RUNS --timeout 300000 --skip-existing --model $4"
  rc=$?
  [ $rc -ne 0 ] && { echo "EXIT $rc at $1 $3 $4"; restore; exit $rc; }
}

HALFORMS='application/prs.hal-forms+json, application/hal+json;q=0.9'
gateway() { # upstream Accept
  UPSTREAM_ACCEPT=${1:-application/ld+json} MCP_LEGACY_DISCOVERY_MODE=static $GATEWAY_COMPOSE up -d --wait php 2>&1 | tail -1
}
cp gateway/config/packages/mcp.yaml.note gateway/config/packages/mcp.yaml
for arm in $ARMS; do
  case $arm in *-halforms*) gateway "$HALFORMS" ;; *) gateway ;; esac
  case $arm in
    admin) demo 0 0; token=$EVAL_ADMIN_GATEWAY_TOKEN; tasks=${TASKS:-T7.1 T7.3 T7.5} ;;
    user) demo 0 0; token=$EVAL_USER_GATEWAY_TOKEN; tasks=${TASKS:-T7.2 T7.4 T5.1} ;;
    user-always) demo 1 0; token=$EVAL_USER_GATEWAY_TOKEN; tasks=${TASKS:-T7.2 T7.4} ;;
    user-explained) demo 0 1; token=$EVAL_USER_GATEWAY_TOKEN; tasks=${TASKS:-T7.2 T7.4} ;;
    user-delete-gated) demo 0 0 1; token=$EVAL_USER_GATEWAY_TOKEN; tasks=${TASKS:-T7.2 T7.4} ;;
    user-explained-gated) demo 0 1 1; token=$EVAL_USER_GATEWAY_TOKEN; tasks=${TASKS:-T7.2 T7.4} ;;
    admin-halforms) demo 0 0 1 1; token=$EVAL_ADMIN_GATEWAY_TOKEN; tasks=${TASKS:-T7.1 T7.3 T7.5} ;;
    user-halforms) demo 0 0 1 1; token=$EVAL_USER_GATEWAY_TOKEN; tasks=${TASKS:-T7.2 T7.4} ;;
    user-halforms-open) demo 0 0 0 1; token=$EVAL_USER_GATEWAY_TOKEN; tasks=${TASKS:-T7.2 T7.4} ;;
    *) echo "EXIT 1 unknown arm $arm"; restore; exit 1 ;;
  esac
  for m in $MODELS; do for t in $tasks; do run $arm $token $t $m; done; done
  echo "$arm done $(date -u +%T)"
done

restore
echo "EXIT 0"
