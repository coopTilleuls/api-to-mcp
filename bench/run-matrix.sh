#!/bin/sh
# Runs both arms on the host it is started on. Usage: nohup sh bench/run-matrix.sh > bench/results/run.log 2>&1 &
set -u
cd "$(dirname "$0")/.."
export APP_SECRET=bench CADDY_MERCURE_JWT_SECRET='!ChangeThisMercureHubJWTSecretKey!'
# The default storage of the hub, on disk: the bench compose file defaults to the in-memory transport.
export MERCURE_EXTRA_DIRECTIVES='transport bolt'
F="-p gwbench -f compose.yaml -f compose.prod.yaml -f bench/compose.bench.yaml"
RATE="${RATE:-50}"
DURATION="${DURATION:-90s}"
mkdir -p bench/results && chmod 777 bench/results

run() {
    arm="$1"; listeners="$2"; name="arm${arm}-l${listeners}"
    echo "== $name $(date -u +%FT%TZ)"
    MCP_LISTEN_DELEGATION="$arm" docker compose $F up -d --force-recreate php
    i=0
    until docker compose $F exec -T php curl -sf -o /dev/null localhost:2019/config/ || [ $i -ge 60 ]; do i=$((i+1)); sleep 1; done
    sleep 3
    (
        sleep 45
        docker compose $F exec -T php curl -s localhost:2019/frankenphp/threads > "bench/results/$name.threads.txt"
        docker stats --no-stream --format '{{.Name}} {{.CPUPerc}} {{.MemUsage}}' "$(docker compose $F ps -q php)" > "bench/results/$name.stats.txt"
    ) &
    MCP_LISTEN_DELEGATION="$arm" LISTENERS="$listeners" RATE="$RATE" DURATION="$DURATION" \
        docker compose $F run --rm k6 run --summary-export "/results/$name.json" /bench/listen.js > "bench/results/$name.k6.txt" 2>&1
    wait
}

for listeners in 4 8 16 64; do run 0 "$listeners"; done
for listeners in 4 8 16 64 256 1000; do run 1 "$listeners"; done

docker compose $F down -v
echo "== done $(date -u +%FT%TZ)"
