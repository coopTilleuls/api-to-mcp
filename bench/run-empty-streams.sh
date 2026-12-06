#!/bin/sh
# Streams that carry nothing, held by PHP, with clients that reopen at once. Usage: setsid nohup sh bench/run-empty-streams.sh > bench/results/empty.log 2>&1 < /dev/null &
set -u
cd "$(dirname "$0")/.."
export APP_SECRET=bench CADDY_MERCURE_JWT_SECRET='!ChangeThisMercureHubJWTSecretKey!' MCP_LISTEN_DELEGATION=0
P="${BENCH_PROJECT:-gwdeliver}"
export IMAGES_PREFIX="${IMAGES_PREFIX:-$P-}"
F="-p $P -f compose.yaml -f compose.prod.yaml -f bench/compose.bench.yaml"

for listeners in 8 64; do
    name="empty-l${listeners}"
    echo "== $name $(date -u +%FT%TZ)"
    docker compose $F up -d --force-recreate php
    i=0
    until docker compose $F exec -T php curl -sf -o /dev/null localhost:2019/config/ || [ $i -ge 60 ]; do i=$((i+1)); sleep 1; done
    sleep 3
    (
        sleep 30
        docker compose $F exec -T php curl -s localhost:2019/frankenphp/threads > "bench/results/$name.threads.json"
        docker stats --no-stream --format '{{.CPUPerc}} {{.MemUsage}}' "$(docker compose $F ps -q php)" > "bench/results/$name.stats.txt"
    ) &
    LISTENERS="$listeners" RATE=50 DURATION=60s \
        docker compose $F run --rm k6 run --summary-export "/results/$name.json" /bench/listen.js > "bench/results/$name.k6.txt" 2>&1
    wait
done
docker compose $F down -v
echo "== done $(date -u +%FT%TZ)"
