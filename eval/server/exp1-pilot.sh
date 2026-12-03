#!/bin/bash
# State-dependent actions pilot: the tier 5 tasks under three conditions, stops on the first failure.
# c-state:  gateway static, publish advertised only on books that can be published now.
# c-always: same gateway, the demo advertises publish on every book (EVAL_ADVERTISE_ALL_ACTIONS=1).
# b:        OpenAPI catalogue, against the same always-advertising demo so refusals carry the same 409 detail.
. ~/hydra-eval/env.sh
cd ~/hydra-eval
R=/home/soyuka/hydra-eval/gateway/var/eval/exp1-pilot
MODELS=${MODELS:-openrouter/openai/gpt-6-luna}
TASKS=${TASKS:-T5.1 T5.2 T5.3 T5.4}
RUNS=${RUNS:-1}

gateway() { # discovery mode
  HYDRA_LEGACY_DISCOVERY=$1 $GATEWAY_COMPOSE up -d --wait php 2>&1 | tail -1
}
advertise() { # 0 or 1
  EVAL_EXTRA_RESOURCES=0 EVAL_ADVERTISE_ALL_ACTIONS=$1 $DEMO_COMPOSE up -d php 2>&1 | tail -1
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
  # 'Dragons of Deltora' is a draft without approval: it advertises publish only when everything is advertised.
  advertised=$(curl -sk "$EVAL_DEMO_BASE_URL/books?title=Dragons%20of%20Deltora" | python3 -c "
import json, ssl, sys, urllib.request
book = json.load(sys.stdin)['hydra:member'][0]['@id']
item = json.load(urllib.request.urlopen('$EVAL_DEMO_BASE_URL' + book, context=ssl._create_unverified_context()))
print(sum('PublishAction' == action['@type'] for action in item.get('potentialAction', [])))")
  [ "$advertised" = "$1" ] || { echo "EXIT 1 demo advertises publish=$advertised, expected $1"; exit 1; }
}
restore() {
  advertise 0 >/dev/null 2>&1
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
advertise 0
for m in $MODELS; do for t in $TASKS; do run $R/c-state C $t $m; done; done
echo "c-state done $(date -u +%T)"

advertise 1
for m in $MODELS; do for t in $TASKS; do run $R/c-always C $t $m; done; done
echo "c-always done $(date -u +%T)"

for m in $MODELS; do for t in $TASKS; do run $R/b B $t $m; done; done
echo "b done $(date -u +%T)"

restore
echo "EXIT 0"
