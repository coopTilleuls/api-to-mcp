#!/bin/sh
# Delivery cells on the host it is started on. Usage: setsid nohup sh bench/run-delivery.sh <cells file> > bench/results/delivery.log 2>&1 < /dev/null &
# A cell is one line: name arm listeners resources changes change_rate call_rate. Arms: delegated, php-bus (PHP holds the streams, SDK bus), php-nobus.
set -u
cd "$(dirname "$0")/.."
export APP_SECRET=bench CADDY_MERCURE_JWT_SECRET='!ChangeThisMercureHubJWTSecretKey!'
P="${BENCH_PROJECT:-gwdeliver}"
export IMAGES_PREFIX="${IMAGES_PREFIX:-$P-}"
BASE="-p $P -f compose.yaml -f compose.prod.yaml -f bench/compose.bench.yaml"
mkdir -p bench/results && chmod 777 bench/results

# On descriptor 3: docker compose reads the standard input.
while read -r name arm listeners resources changes change_rate call_rate <&3; do
    case "$name" in ''|'#'*) continue ;; esac
    F="$BASE"; delegation=0
    case "$arm" in
        delegated) delegation=1 ;;
        php-bus) F="$BASE -f bench/compose.bus.yaml" ;;
    esac
    echo "== $name $arm $(date -u +%FT%TZ)"
    MCP_LISTEN_DELEGATION="$delegation" docker compose $F up -d --force-recreate php
    i=0
    until docker compose $F exec -T php curl -sf -o /dev/null localhost:2019/config/ || [ $i -ge 90 ]; do i=$((i+1)); sleep 1; done
    sleep 3
    docker stats --no-stream --format '{{.MemUsage}}' "$(docker compose $F ps -q php)" > "bench/results/$name.mem-idle.txt"
    (
        sleep 9
        docker stats --no-stream --format '{{.CPUPerc}} {{.MemUsage}}' "$(docker compose $F ps -q php)" > "bench/results/$name.mem-held.txt"
        docker compose $F exec -T php curl -s localhost:2019/frankenphp/threads > "bench/results/$name.threads-held.json"
        if [ "${HEAP:-0}" = 1 ]; then
            docker compose $F exec -T php curl -s 'localhost:2019/debug/pprof/heap' > "bench/results/$name.heap.pb.gz"
            docker compose $F exec -T php curl -s 'localhost:2019/debug/pprof/goroutine?debug=1' | head -60 > "bench/results/$name.goroutines.txt"
            docker compose $F exec -T php curl -s 'localhost:2019/debug/pprof/heap?debug=1' | grep -E '^# (HeapInuse|StackInuse|Sys|HeapSys|HeapIdle|HeapReleased|NumGC|GCSys) ' > "bench/results/$name.memstats.txt"
        fi
        sleep 8
        docker compose $F exec -T php curl -s localhost:2019/frankenphp/threads > "bench/results/$name.threads-load.json"
        docker stats --no-stream --format '{{.CPUPerc}} {{.MemUsage}}' "$(docker compose $F ps -q php)" > "bench/results/$name.mem-load.txt"
    ) &
    MCP_LISTEN_DELEGATION="$delegation" LISTENERS="$listeners" RESOURCES="$resources" CHANGES="$changes" CHANGE_RATE="$change_rate" CALL_RATE="$call_rate" \
        docker compose $F run --rm loadgen > "bench/results/$name.json" 2> "bench/results/$name.err.txt"
    wait
    docker compose $F logs php 2>&1 | grep -c '"level":"error"' > "bench/results/$name.caddy-errors.txt"
    cat "bench/results/$name.json"
done 3< "$1"

docker compose $BASE down -v
echo "== done $(date -u +%FT%TZ)"
