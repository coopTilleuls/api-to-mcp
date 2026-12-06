#!/bin/sh
# Delegated arm with the hub's in-memory transport. Usage: setsid nohup sh bench/run-local-transport.sh > bench/results/run-local.log 2>&1 &
set -u
cd "$(dirname "$0")/.."
export APP_SECRET=bench CADDY_MERCURE_JWT_SECRET='!ChangeThisMercureHubJWTSecretKey!'
export MERCURE_EXTRA_DIRECTIVES='transport local' MCP_LISTEN_DELEGATION=1
F="-p gwbench -f compose.yaml -f compose.prod.yaml -f bench/compose.bench.yaml"
RATE="${RATE:-50}"
DURATION="${DURATION:-90s}"

for listeners in 4 8 16 64 256 1000; do
    name="arm2-l${listeners}"
    echo "== $name $(date -u +%FT%TZ)"
    docker compose $F up -d --force-recreate php
    i=0
    until docker compose $F exec -T php curl -sf -o /dev/null localhost:2019/config/ || [ $i -ge 60 ]; do i=$((i+1)); sleep 1; done
    sleep 3
    (
        sleep 45
        docker compose $F exec -T php curl -s localhost:2019/frankenphp/threads > "bench/results/$name.threads.txt"
        docker stats --no-stream --format '{{.Name}} {{.CPUPerc}} {{.MemUsage}}' "$(docker compose $F ps -q php)" > "bench/results/$name.stats.txt"
    ) &
    LISTENERS="$listeners" RATE="$RATE" DURATION="$DURATION" \
        docker compose $F run --rm k6 run --summary-export "/results/$name.json" /bench/listen.js > "bench/results/$name.k6.txt" 2>&1
    wait
done
docker compose $F logs php 2>&1 | grep -c '"level":"error"' > bench/results/arm2-last-run-caddy-errors.txt
docker compose $F down -v
echo "== done $(date -u +%FT%TZ)"
