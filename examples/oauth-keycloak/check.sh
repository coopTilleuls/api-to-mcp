#!/usr/bin/env bash
# End-to-end check of the gateway's OAuth support against the stack of compose.yaml. Needs bash, curl, jq, sha256sum and docker compose.
# Usage: docker compose up -d --build --wait && ./check.sh
set -uo pipefail
cd "$(dirname "$0")"

GATEWAY=http://localhost:28481
UPSTREAM=http://localhost:28482
ISSUER=http://localhost:28480/realms/gateway-demo
RESOURCE=$GATEWAY/mcp
TOKEN_ENDPOINT=$ISSUER/protocol/openid-connect/token
GATEWAY_CLIENT=hydra-gateway
UPSTREAM_AUDIENCE=bookshop-api

TMP=$(mktemp -d)
trap 'rm -rf "$TMP"' EXIT
FAILED=0
STARTED=$(date -u +%Y-%m-%dT%H:%M:%SZ)

pass() { echo "PASS  $1"; }
fail() { echo "FAIL  $1"; FAILED=1; }
check() { if [ "$2" = "$3" ]; then pass "$1"; else fail "$1 (expected: $3, got: $2)"; fi; }

# The password grant only exists on the test-only clients (check-cli, check-cli-upstream).
grant() { curl -s "$TOKEN_ENDPOINT" -d grant_type=password -d "client_id=$1" -d "username=$2" -d "password=$2"; }
token() { grant "$@" | jq -r .access_token; }
sha() { printf %s "$1" | sha256sum | cut -d' ' -f1; }

# MCP 2026-07-28, stateless: one POST per call. Sets STATUS and BODY (the JSON-RPC answer).
rpc() {
  local authorization=() payload
  [ -n "$1" ] && authorization=(-H "Authorization: Bearer $1")
  payload=$(jq -cn --arg name "$2" --argjson arguments "$3" '{jsonrpc: "2.0", id: 1, method: "tools/call", params: {name: $name, arguments: $arguments, _meta: {
    "io.modelcontextprotocol/protocolVersion": "2026-07-28", "io.modelcontextprotocol/clientCapabilities": {}, "io.modelcontextprotocol/clientInfo": {name: "check.sh", version: "1.0"}}}}')
  STATUS=$(curl -s -o "$TMP/body" -D "$TMP/headers" -w '%{http_code}' -X POST "$RESOURCE" "${authorization[@]}" \
    -H 'Content-Type: application/json' -H 'Accept: application/json, text/event-stream' \
    -H 'MCP-Protocol-Version: 2026-07-28' -H 'Mcp-Method: tools/call' -H "Mcp-Name: $2" -d "$payload")
  if grep -qi '^content-type: text/event-stream' "$TMP/headers"; then BODY=$(sed -n 's/^data: //p' "$TMP/body" | tail -n 1); else BODY=$(cat "$TMP/body"); fi
}
challenge() { grep -i '^www-authenticate:' "$TMP/headers" | tr -d '\r'; }
actions() { jq -c '[.result.structuredContent.actions[]?.action]' <<<"$BODY" 2>/dev/null; }
upstream_log() { docker compose logs --no-log-prefix --since "$STARTED" upstream | jq -cR 'fromjson? | select(.token_sha256)'; }

READ='{"uri": "/books/1"}'
PUBLISH='{"uri": "/books/1", "action": "publish", "payload": {}}'

echo "1. No token"
rpc '' read_api_resource "$READ"
check "POST /mcp without a token answers 401" "$STATUS" 401
METADATA_URL=$(challenge | sed -n 's/.*resource_metadata="\([^"]*\)".*/\1/p')
check "the challenge names the metadata document" "$METADATA_URL" "$GATEWAY/.well-known/oauth-protected-resource/mcp"
METADATA=$(curl -s "$METADATA_URL")
check "the metadata document names the Keycloak realm as authorization server" "$(jq -c .authorization_servers <<<"$METADATA")" "[\"$ISSUER\"]"
check "the metadata document names the configured resource" "$(jq -r .resource <<<"$METADATA")" "$RESOURCE"

echo "2. Two users, one item"
ALICE=$(token check-cli alice)
BOB=$(token check-cli bob)
rpc "$ALICE" read_api_resource "$READ"; ALICE_ACTIONS=$(actions)
check "alice (admin) reads /books/1 and is offered publish" "$STATUS $ALICE_ACTIONS" '200 ["publish"]'
rpc "$BOB" read_api_resource "$READ"; BOB_ACTIONS=$(actions)
check "bob (user) reads /books/1 and is offered nothing" "$STATUS $BOB_ACTIONS" '200 []'
if [ "$ALICE_ACTIONS" != "$BOB_ACTIONS" ]; then pass "the two users get different actions"; else fail "the two users get different actions"; fi

echo "3. The write action"
rpc "$ALICE" invoke_api_operation "$PUBLISH"
check "alice publishes the book" "$STATUS $(jq -r '.result.isError' <<<"$BODY") $(jq -r '.result.content[0].text | fromjson | "\(.status) by \(.publishedBy)"' <<<"$BODY")" '200 false published by alice'
rpc "$BOB" invoke_api_operation "$PUBLISH"
check "bob's attempt is refused by the gateway, which read that the API does not offer it to him" "$STATUS $(jq -r '.result.isError' <<<"$BODY")" '200 true'

echo "4. A token for the upstream API, not for the gateway"
DIRECT=$(token check-cli-upstream alice)
rpc "$DIRECT" read_api_resource "$READ"
check "the gateway refuses it with 401" "$STATUS" 401
check "with an invalid_token challenge" "$(challenge | grep -c 'error="invalid_token"')" 1

echo "5. What the upstream received"
LOG=$(upstream_log)
check "the upstream received requests" "$([ "$(jq -s length <<<"$LOG")" -gt 0 ] && echo yes)" yes
check "every token it received was issued to $GATEWAY_CLIENT for $UPSTREAM_AUDIENCE and accepted" \
  "$(jq -cs --arg azp "$GATEWAY_CLIENT" --arg aud "$UPSTREAM_AUDIENCE" 'all(.[]; .azp == $azp and .aud == $aud and (has("refused") | not))' <<<"$LOG")" true
check "it served both users" "$(jq -s '[.[].sub] | unique | length' <<<"$LOG")" 2
for inbound in "$ALICE" "$BOB" "$DIRECT"; do
  if grep -q "$(sha "$inbound")" <<<"$LOG"; then fail "an inbound token reached the upstream"; else pass "an inbound token never reached the upstream (sha256 $(sha "$inbound" | cut -c1-12)… absent from its log)"; fi
done

echo "6. The upstream decides on its own"
check "the upstream itself refuses alice's gateway token" "$(curl -s -o /dev/null -w '%{http_code}' -H "Authorization: Bearer $ALICE" "$UPSTREAM/books/1")" 401
check "and logs it as refused for its audience (the sha256 comparison of step 5 is sound)" \
  "$(upstream_log | jq -r --arg sha "$(sha "$ALICE")" 'select(.token_sha256 == $sha) | .refused')" audience
# The exchange the gateway does, done by hand with its (example) credentials, to ask the upstream what the gateway never asks for bob.
BOB_UPSTREAM=$(curl -s -u "$GATEWAY_CLIENT:example-gateway-secret" "$TOKEN_ENDPOINT" -d grant_type=urn:ietf:params:oauth:grant-type:token-exchange \
  -d "subject_token=$BOB" -d subject_token_type=urn:ietf:params:oauth:token-type:access_token -d "audience=$UPSTREAM_AUDIENCE" | jq -r .access_token)
check "the upstream itself answers 403 to a publication by bob" "$(curl -s -o /dev/null -w '%{http_code}' -X POST -H "Authorization: Bearer $BOB_UPSTREAM" "$UPSTREAM/books/1/publication")" 403
rpc "$BOB_UPSTREAM" read_api_resource "$READ"
check "and the gateway refuses the exchanged token, which is not for it" "$STATUS" 401

echo "7. Tampered tokens"
rpc "${ALICE%??????}AAAAAA" read_api_resource "$READ"
check "a token with a broken signature answers 401" "$STATUS" 401
IFS=. read -r HEADER PAYLOAD SIGNATURE <<<"$BOB"
FORGED=$(jq -Rr '@base64d' <<<"$PAYLOAD=="  2>/dev/null | jq -c '.realm_access.roles += ["admin"]' | base64 -w0 | tr '+/' '-_' | tr -d '=')
rpc "$HEADER.$FORGED.$SIGNATURE" read_api_resource "$READ"
check "bob's token with an added admin role answers 401" "$STATUS" 401

echo "8. Keycloak stopped"
FRESH=$(token check-cli bob)
docker compose stop keycloak >/dev/null 2>&1
rpc "$FRESH" read_api_resource "$READ"
check "a token that still has to be exchanged answers 503, not 401" "$STATUS" 503
check "without a challenge" "$(challenge | wc -l)" 0
rpc "$ALICE" read_api_resource "$READ"
check "a caller whose exchanged token is still valid is served meanwhile" "$STATUS" 200
docker compose start keycloak >/dev/null 2>&1
for _ in $(seq 60); do curl -sf "$ISSUER/.well-known/openid-configuration" >/dev/null && break; sleep 2; done
rpc "$(token check-cli bob)" read_api_resource "$READ"
check "the gateway recovers once Keycloak is back" "$STATUS" 200

echo "9. A session ended at Keycloak (open point, see docs/oauth.md)"
SESSION=$(grant check-cli alice)
curl -s -o /dev/null "$ISSUER/protocol/openid-connect/logout" -d client_id=check-cli -d "refresh_token=$(jq -r .refresh_token <<<"$SESSION")"
rpc "$(jq -r .access_token <<<"$SESSION")" read_api_resource "$READ"
echo "INFO  a token whose session was logged out, not yet expired: HTTP $STATUS (Keycloak refuses the exchange with invalid_request, which the gateway reports as 503)"

[ "$FAILED" = 0 ] && echo "All checks passed." || echo "Some checks FAILED."
exit "$FAILED"
