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
  EVAL_EXTRA_RESOURCES=0 EVAL_ADVERTISE_ALL_ACTIONS=$1 $DEMO_COMPOSE up -d --wait php 2>&1 | tail -1
  # Metadata cached by an older api-platform/core does not unserialize into the current classes.
  $DEMO_COMPOSE exec -T php bin/console cache:pool:clear --all -q
  $GATEWAY_COMPOSE exec -T php bin/console cache:clear -q
  $GATEWAY_COMPOSE exec -T php bin/console cache:pool:clear cache.app -q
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
