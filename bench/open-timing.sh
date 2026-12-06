#!/bin/sh
# Time to first byte of N sequential delegated listen requests, no other load.
N="${1:-5}"; i=0
while [ $i -lt "$N" ]; do
  curl -s -o /dev/null -m 2 -w '%{time_starttransfer}\n' http://127.0.0.1:3190/mcp \
    -H 'Content-Type: application/json' -H 'Accept: application/json, text/event-stream' \
    -H 'Mcp-Protocol-Version: 2026-07-28' -H 'Mcp-Method: subscriptions/listen' -H 'Host: localhost' \
    -d "{\"jsonrpc\":\"2.0\",\"id\":\"t$i\",\"method\":\"subscriptions/listen\",\"params\":{\"notifications\":{\"toolsListChanged\":true},\"_meta\":{\"io.modelcontextprotocol/protocolVersion\":\"2026-07-28\",\"io.modelcontextprotocol/clientCapabilities\":{},\"io.modelcontextprotocol/clientInfo\":{\"name\":\"t\",\"version\":\"1\"}}}}"
  i=$((i+1))
done
