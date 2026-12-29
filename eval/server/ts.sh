#!/bin/bash
# Tool search vs groups on one demo and one gateway (b5ee338 + flat honored under 2026-07-28, port 18210, flat mode):
#   F  stock OpenCode 1.19.6, every typed tool listed      G  OpenCode fork 98b19409dd, groups inline
#   F2 OpenCode 2.6.6, Code Mode off (tools listed flat)   TS OpenCode 2.6.6, Code Mode on (native tool search)
# Conditions are interleaved per task so provider drift hits them alike. Grid at N=0 on the 19 tasks, then scaling at
# N=10/40/100 on the 5 scaling tasks, 3 models, k=3. Stops on the first failure or when OpenRouter credit runs low.
. ~/hydra-eval/env.sh
cd ~/hydra-eval
E=/home/soyuka/hydra-eval
G=$E/gateway-b5ee338
GATEWAY_TS="env IMAGES_PREFIX=hydra-eval-gateway- HYDRA_LEGACY_DISCOVERY=flat docker compose -p hydra-eval-gateway-ts -f compose.yaml -f compose.override.yaml -f compose.eval.yaml"
OUT=${OUT:-$G/var/eval/tsg}
CONDITIONS=${CONDITIONS:-F G F2 TS}
MODELS=${MODELS:-openrouter/openai/gpt-6-luna openrouter/google/gemini-3.5-flash-lite openrouter/deepseek/deepseek-v4.1-flash}
MIN_CREDIT=${MIN_CREDIT:-0.25}
declare -A IMAGE=([F]=hydra-eval-runner [G]=hydra-eval-runner-groups [F2]=hydra-eval-runner-ts [TS]=hydra-eval-runner-ts)
PROJECTS="EVAL_TEST_HYDRA_DIR=$E/test-hydra-flat-18210 EVAL_TEST_HYDRA_GROUPS_DIR=$E/test-hydra-groups-18210 EVAL_TEST_HYDRA_FLAT2_DIR=$E/test-hydra-flat2-mcp EVAL_TEST_HYDRA_TOOLSEARCH_DIR=$E/test-hydra-toolsearch-mcp"

credit_ok() {
  . $E/openrouter.env
  curl -s https://openrouter.ai/api/v1/credits -H "Authorization: Bearer $OPENROUTER_API_KEY" \
    | python3 -c "import json,sys;d=json.load(sys.stdin)['data'];r=d['total_credits']-d['total_usage'];print(f'credit {r:.2f}');sys.exit(r<$MIN_CREDIT)"
}
run() { # cond dir task model
  docker run --rm --network host --env-file $E/openrouter.env -e EVAL_EXTRA_RESOURCES=$n -e EVAL_RESULTS_DIR=$2 -e EVAL_OC_IMAGE=${IMAGE[$1]} \
    -v /var/run/docker.sock:/var/run/docker.sock -v $E:$E -w $G hydra-eval-runner \
    bash -c ". ../env.sh && env EVAL_GATEWAY_MCP_URL=https://localhost:18210/mcp $PROJECTS node eval/run.mjs --condition $1 --task $3 --runs 3 --skip-existing --model $4"
  rc=$?
  [ $rc -ne 0 ] && { echo "EXIT $rc at $1 N=$n $3 $4"; EVAL_EXTRA_RESOURCES=0 $DEMO_COMPOSE up -d --wait php >/dev/null 2>&1; exit $rc; }
}
block() { # dir task model
  credit_ok || { echo "EXIT 3 low credit before N=$n $2 $3"; EVAL_EXTRA_RESOURCES=0 $DEMO_COMPOSE up -d --wait php >/dev/null 2>&1; exit 3; }
  for c in $CONDITIONS; do run $c $OUT/$(echo $c | tr A-Z a-z)/$1 $2 $3; done
}
resize() {
  EVAL_EXTRA_RESOURCES=$n $DEMO_COMPOSE up -d --wait php 2>&1 | tail -1
  (cd $G && $GATEWAY_TS exec -T php bin/console cache:clear -q && $GATEWAY_TS exec -T php bin/console cache:pool:clear cache.app -q)
}

mkdir -p $OUT
[ -f $OUT/demo-snapshot.tgz ] || tar -czf $OUT/demo-snapshot.tgz -C $E demo.eval.yaml demo/api/src demo/api/config demo/api/migrations demo/api/composer.lock
TASKS=$(grep -oP "id: '\KT[0-9.]+" $G/eval/tasks.mjs)
n=0; resize
for m in $MODELS; do
  for t in $TASKS; do block grid $t $m; done
  echo "grid done $m $(date -u +%T)"
done
for n in 10 40 100; do
  echo "=== N=$n $(date -u +%T)"
  resize
  for m in $MODELS; do
    for t in T1.1 T1.3 T2.1 T2.4 T4.1; do block scaling/n$n $t $m; done
  done
  echo "scaling done N=$n $(date -u +%T)"
done
n=0; EVAL_EXTRA_RESOURCES=0 $DEMO_COMPOSE up -d --wait php 2>&1 | tail -1
echo "EXIT 0"
