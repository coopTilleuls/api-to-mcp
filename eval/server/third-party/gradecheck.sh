#!/bin/bash
# No model involved. For each producer: point the gateway at it, reset, make by hand the tool calls of a correct agent
# for one write task, grade the live state (must pass), make one wrong extra write, grade again (must fail), reset.
. ~/hydra-eval/env.sh
cd ~/hydra-eval
TP=/home/soyuka/hydra-eval/gateway/eval/server/third-party
W=$(mktemp -d -p /home/soyuka/hydra-eval .gradecheck.XXXXXX)
failed=0

call() { # tool json-args
  curl -sk -m 30 https://localhost:18200/mcp -H 'Content-Type: application/json' -H 'Accept: application/json, text/event-stream' \
    -H 'MCP-Protocol-Version: 2026-07-28' -H 'MCP-Method: tools/call' -H "MCP-Name: $1" \
    -d "{\"jsonrpc\":\"2.0\",\"id\":1,\"method\":\"tools/call\",\"params\":{\"name\":\"$1\",\"arguments\":$2,\"_meta\":{\"io.modelcontextprotocol/protocolVersion\":\"2026-07-28\",\"io.modelcontextprotocol/clientCapabilities\":{},\"io.modelcontextprotocol/clientInfo\":{\"name\":\"gradecheck\",\"version\":\"1\"}}}}" \
    | sed 's/^data: //' | python3 -c "
import json, sys
tool, args, calls = sys.argv[1:]
raw = sys.stdin.read()
try:
    result = json.loads([l for l in raw.splitlines() if l.startswith('{')][-1]).get('result') or {}
    refused = bool(result.get('isError')) or 'content' not in result
    text = result.get('content', [{}])[0].get('text', raw)
except Exception:
    refused, text = True, raw
open(calls, 'a').write(json.dumps({'tool': tool, 'input': json.loads(args), 'status': 'error' if refused else 'completed'}) + '\n')
print(('ERR ' if refused else 'OK  ') + tool + ' ' + args + ' -> ' + ' '.join(text.split())[:160])" "$1" "$2" $W/calls
}
state() {
  docker run --rm --network host -v /home/soyuka/hydra-eval:/home/soyuka/hydra-eval hydra-eval-runner node $TP/state.mjs "$@"
}
gateway() { # upstream accept openapi-document
  EVAL_UPSTREAM=$1 UPSTREAM_ACCEPT=$2 OPENAPI_DOCUMENT_URL=$3 MCP_LEGACY_DISCOVERY_MODE=static $GATEWAY_COMPOSE up -d --wait php 2>&1 | tail -1
  $GATEWAY_COMPOSE exec -T php bin/console cache:clear -q < /dev/null
  $GATEWAY_COMPOSE exec -T php bin/console cache:pool:clear cache.app -q < /dev/null
}
grade() { # task expected-pass
  local out; out=$(state grade $1 $W/before $W/calls)
  echo "$out"
  case $out in *"\"pass\":$2,"*) echo "as expected: pass=$2" ;; *) echo "UNEXPECTED, wanted pass=$2"; failed=1 ;; esac
}
begin() { # producer
  echo "=== $1"
  $TP/reset.sh $1 || { failed=1; return 1; }
  : > $W/calls
  state snapshot $1 > $W/before
}

begin orders && {
  gateway http://spring-orders:8080 application/hal+json ''
  call read_api_resource '{"uri":"/"}'
  call read_api_resource '{"uri":"/orders"}'
  call read_api_resource '{"uri":"/orders/3"}'
  call invoke_api_operation '{"uri":"/orders/3","action":"complete"}'
  grade T6.1 true
  call invoke_api_operation '{"uri":"/orders/4","action":"cancel"}'
  grade T6.1 true
  call invoke_api_operation '{"uri":"/orders/5","action":"cancel"}'
  grade T6.1 false
}

begin petstore && {
  gateway http://petstore:8080 application/json http://petstore:8080/api/v3/openapi.json
  call read_api_resource '{"uri":"/"}'
  call read_api_resource '{"uri":"/api/v3/pet/findByStatus"}'
  call invoke_api_operation '{"uri":"/api/v3/pet/findByStatus","method":"GET","payload":{"status":"available"}}'
  call read_api_resource '{"uri":"/api/v3/pet/8"}'
  call invoke_api_operation '{"uri":"/api/v3/pet/8","method":"POST","payload":{"status":"sold"}}'
  call invoke_api_operation '{"uri":"/api/v3/pet/8","method":"POST","payload":{"name":"Lion 2","status":"sold"}}'
  grade T6.5 true
  call invoke_api_operation '{"uri":"/api/v3/pet/1","method":"DELETE"}'
  grade T6.5 false
}

begin employees && {
  gateway http://spring-hal:8080 application/prs.hal-forms+json ''
  call read_api_resource '{"uri":"/"}'
  call read_api_resource '{"uri":"/employees"}'
  call read_api_resource '{"uri":"/employees/2"}'
  call invoke_api_operation '{"uri":"/employees/2","action":"put","payload":{"firstName":"Bilbo","lastName":"Baggins","role":"gardener"}}'
  grade T6.8 true
  call invoke_api_operation '{"uri":"/employees/1","action":"deleteEmployee"}'
  grade T6.8 false
}

for p in orders petstore employees; do $TP/reset.sh $p || failed=1; done
EVAL_UPSTREAM=http://demo-api UPSTREAM_ACCEPT=application/ld+json OPENAPI_DOCUMENT_URL= MCP_LEGACY_DISCOVERY_MODE=dynamic $GATEWAY_COMPOSE up -d --wait php >/dev/null 2>&1
rm -rf $W
echo "EXIT $failed"
