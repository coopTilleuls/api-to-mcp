#!/bin/bash
# probe-mcp.sh [url]: initialize + tools/list on a gateway, prints the tool names, then read_api_resource("/")
U=${1:-https://localhost:18220/mcp}
h=(-H 'Content-Type: application/json' -H 'Accept: application/json, text/event-stream')
SID=$(curl -sk -D - -o /dev/null -X POST $U "${h[@]}" --data '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18","capabilities":{},"clientInfo":{"name":"probe","version":"1"}}}' | awk 'tolower($1)=="mcp-session-id:"{print $2}' | tr -d '\r')
echo "sid=$SID"
curl -sk -X POST $U "${h[@]}" -H "Mcp-Session-Id: $SID" -H 'MCP-Protocol-Version: 2025-06-18' --data '{"jsonrpc":"2.0","method":"notifications/initialized"}' >/dev/null
curl -sk -X POST $U "${h[@]}" -H "Mcp-Session-Id: $SID" -H 'MCP-Protocol-Version: 2025-06-18' --data '{"jsonrpc":"2.0","id":2,"method":"tools/list"}' \
  | python3 -c 'import json,sys
s=sys.stdin.read(); s=next((l[5:] for l in s.splitlines() if l.startswith("data:")), s)
n=sorted(t["name"] for t in json.loads(s)["result"]["tools"]); print(len(n), n)'
