# Listen baseline benchmark

Measures what `subscriptions/listen` costs today, with PHP holding the stream: one FrankenPHP worker thread is busy for each open listener, and `tools/list` latency shows what the remaining threads can still serve.

Needs only docker. Run from the repository root.

```sh
export APP_SECRET=bench CADDY_MERCURE_JWT_SECRET='!ChangeThisMercureHubJWTSecretKey!'
F="-p gwbench -f compose.yaml -f compose.prod.yaml -f bench/compose.bench.yaml"

docker compose $F up -d --build php
LISTENERS=50 RATE=20 DURATION=60s docker compose $F run --rm k6 run /bench/listen-baseline.js

docker compose $F down -v
```

The gateway listens on `http://127.0.0.1:3190`, prod mode, worker mode, plain HTTP.

## Environment variables

| Variable | Default | Effect |
| --- | --- | --- |
| `BENCH_THREADS` | `8` | FrankenPHP `num_threads` and worker `num`. Set it when starting the stack. |
| `LISTENERS` | `50` | Concurrent `subscriptions/listen` requests held open. |
| `RATE` | `20` | `tools/list` requests per second (constant arrival rate). |
| `DURATION` | `60s` | Length of both scenarios. |
| `HOST_HEADER` | `localhost` | Host header sent by k6; the SDK refuses other hosts such as `php`. |

The stream lifetime is the SDK default, 30 seconds. With the default `subscriptions.bus: none` the bundle ignores `subscriptions.lifetime`, so it cannot be set by env without changing the bus.

## Reading the numbers

- `listen_open_failures`: listen requests that did not return a 200 with the `acknowledged` frame. Rises once every thread is held and new listens queue or time out.
- `listen_stream_seconds`: how long each stream was held before the server closed it. Close to the lifetime when healthy. Streams cut by the end of the test are not recorded.
- `http_req_duration{scenario:calls}`: `tools/list` latency while the listeners hold threads. Compare the p95 across `LISTENERS` values: it jumps when listeners reach `BENCH_THREADS`.
- `http_req_duration{scenario:listeners}`: duration of the held requests, not a latency.

No thresholds: the script measures, it does not gate.
