#!/bin/bash
# Claude Code batch on the isolated Claude target (demo hydra-eval-demo-claude :18144, gateway-claude :18220), never the
# OpenCode one: CF (every typed tool, tool search off), CTS (Claude Code tool search), CG (groups through eval/groups-shim).
# Conditions interleaved per task, Haiku 5.5, grid at N=0 on the 19 tasks then scaling at N=10/40/100 on the 5 scaling
# tasks, k=3. Stops on the first guard abort or when the summed cost of the cc results passes MAX_SPEND.
. ~/hydra-eval/env.claude.sh
cd ~/hydra-eval
E=/home/soyuka/hydra-eval
GC=$E/gateway-claude
OUT=${OUT:-$GC/var/eval/cc}
CONDITIONS=${CONDITIONS:-CF CTS CG}
MODELS=${MODELS:-claude-haiku-5-5}
MAX_SPEND=${MAX_SPEND:-40}

spend_ok() {
  python3 - "$OUT" "$MAX_SPEND" <<'EOF'
import glob, json, sys
total = 0.0
for f in glob.glob(f'{sys.argv[1]}/**/*.json', recursive=True):
    try:
        total += (json.load(open(f)).get('usage') or {}).get('cost') or 0
    except (ValueError, OSError):
        pass
print(f'spend {total:.4f}')
sys.exit(total > float(sys.argv[2]))
EOF
}
run() { # cond dir task model
  docker run --rm --network host -e EVAL_CLAUDE_MODELS=${MODELS// /,} -e EVAL_EXTRA_RESOURCES=$n -e EVAL_RESULTS_DIR=$2 \
    -v /var/run/docker.sock:/var/run/docker.sock -v $E:$E -w $GC hydra-eval-runner \
    bash -c ". ../env.claude.sh && node eval/run.mjs --condition $1 --task $3 --runs 3 --skip-existing --model $4"
  rc=$?
  [ $rc -ne 0 ] && { echo "EXIT $rc at $1 N=$n $3 $4"; EVAL_EXTRA_RESOURCES=0 $DEMO_COMPOSE_CLAUDE up -d --wait php >/dev/null 2>&1; exit $rc; }
}
block() { # dir task model
  spend_ok || { echo "EXIT 3 spend over \$$MAX_SPEND before N=$n $2 $3"; EVAL_EXTRA_RESOURCES=0 $DEMO_COMPOSE_CLAUDE up -d --wait php >/dev/null 2>&1; exit 3; }
  for c in $CONDITIONS; do run $c $OUT/$(echo $c | tr A-Z a-z)/$1 $2 $3; done
}
resize() {
  EVAL_EXTRA_RESOURCES=$n $DEMO_COMPOSE_CLAUDE up -d --wait php 2>&1 | tail -1
  (cd $GC && $GATEWAY_COMPOSE_CLAUDE exec -T php bin/console cache:clear -q && $GATEWAY_COMPOSE_CLAUDE exec -T php bin/console cache:pool:clear cache.app -q)
}

mkdir -p $OUT
[ -f $OUT/demo-snapshot.tgz ] || tar -czf $OUT/demo-snapshot.tgz -C $E demo.claude.yaml demo/api/src demo/api/config demo/api/migrations demo/api/composer.lock
TASKS=$(grep -oP "id: '\KT[0-9.]+" $GC/eval/tasks.mjs)
n=0; resize
for m in $MODELS; do
  for t in $TASKS; do block grid $t $m; echo "block done grid $t $(date -u +%T)"; done
  echo "grid done $m $(date -u +%T)"
done
for n in 10 40 100; do
  echo "=== N=$n $(date -u +%T)"
  resize
  for m in $MODELS; do
    for t in T1.1 T1.3 T2.1 T2.4 T4.1; do block scaling/n$n $t $m; echo "block done N=$n $t $(date -u +%T)"; done
  done
  echo "scaling done N=$n $(date -u +%T)"
done
n=0; EVAL_EXTRA_RESOURCES=0 $DEMO_COMPOSE_CLAUDE up -d --wait php 2>&1 | tail -1
echo "EXIT 0"
