# OAuth with Keycloak, end to end

Three containers that show the whole flow of `GATEWAY_AUTH=oauth` with `UPSTREAM_AUTH=exchange`:

| Service | Image | On the host | Role |
| --- | --- | --- | --- |
| `keycloak` | `quay.io/keycloak/keycloak:26.8.2` | http://localhost:28480 | authorization server, realm `gateway-demo` imported from `keycloak/realm.json` |
| `gateway` | built from the `Dockerfile` of this repository (`frankenphp_prod`) | http://localhost:28481/mcp | the MCP gateway, an OAuth resource server |
| `upstream` | `node:22-alpine` running `upstream/server.mjs` | http://localhost:28482 | a small Hydra API that validates tokens itself |

```console
docker compose up -d --build --wait
./check.sh
docker compose down -v
```

The compose project is named `oauth-keycloak-example`. Ports are bound to 127.0.0.1 only.

Everything here is an example: the passwords, the client secret and the application secrets in `compose.yaml` and `keycloak/realm.json` are
throwaway values, Keycloak runs in `start-dev` mode over plain HTTP with an in-memory database. Do not reuse any of it.

## What is in the realm

| Client | Kind | Why |
| --- | --- | --- |
| `mcp-client` | public, authorization code with PKCE S256, redirect URIs `http://localhost:*` and `http://127.0.0.1:*` | what an MCP client logs in with. An audience mapper puts `hydra-gateway` in the `aud` of its tokens. |
| `hydra-gateway` | confidential, secret `example-gateway-secret`, no login flow, "Standard token exchange" enabled | the gateway at the token endpoint and at the introspection endpoint. An audience mapper makes `bookshop-api` an audience it may ask for. |
| `bookshop-api` | no flow at all | the name of the upstream API: the audience of exchanged tokens. |
| `check-cli` | **test only**: public, password grant | lets `check.sh` get user tokens for the gateway without a browser. Same audience mapper as `mcp-client`. |
| `check-cli-upstream` | **test only**: public, password grant | lets `check.sh` get a token for `bookshop-api` and not for the gateway, to see the gateway refuse it. |

Remove the two `check-cli*` clients from anything that is not a test: the password grant hands the user's password to the client.

Users: `alice` / `alice` (realm roles `admin`, `user`) and `bob` / `bob` (realm role `user`). Keycloak admin console: http://localhost:28480, `admin` / `admin`.

The gateway client keeps "Full scope allowed", so the realm roles of the user are in the exchanged token (`realm_access.roles`), where the upstream reads them.

Nothing in the realm is there for token introspection: Keycloak 26.8.2 lets any confidential client introspect with its id and secret, and `hydra-gateway`
is one. It answered `{"active": false}` for a token whose session was logged out, for a tampered one, and for a token that does not name the
introspecting client in `aud`; a public client is refused (HTTP 403, "Client not allowed."), a wrong secret too (HTTP 401).

## The upstream API

`upstream/server.mjs` verifies the RS256 signature of every bearer token against the keys of the realm, then `iss`, `exp` and `aud`: it only accepts
`bookshop-api`. A token issued for the gateway is refused with 401, so forwarding the caller's token would not work. It serves `/` (entry point), `/books`,
`/books/1`, and `POST /books/1/publication`. `/books/1` carries a `potentialAction` (publish) only for a token with the `admin` role, and the publication
answers 403 to anyone else. Publishing changes nothing, so the check can be run again.

Each request is logged as one JSON line with `azp`, `aud`, `sub`, the roles and the SHA-256 of the token, never the token:

```console
docker compose logs upstream
```

## Networking

The issuer is a string: the `iss` of the tokens, the `OAUTH_ISSUER` of the gateway and the URL the gateway fetches the keys from must be the same, and a
browser on the host must reach it too. Here it is `http://localhost:28480/realms/gateway-demo`.

For `localhost:28480` to be Keycloak from inside the gateway container as well, Keycloak joins the network namespace of the gateway
(`network_mode: service:gateway`) and listens on 28480 there (`KC_HTTP_PORT`). `KC_HOSTNAME=http://localhost:28480` fixes the issuer whatever
name a request came by. Both ports are published by the `gateway` service because it owns the namespace; that is also why Keycloak can be stopped
while the gateway stays reachable.

The upstream is on the compose network. It fetches the keys of Keycloak at `http://keycloak:28480/…/certs`, `keycloak` being a network alias of
the gateway's namespace. It compares `iss` with the public issuer string and does not fetch it.

Why not a dedicated host name: `localhost` is the one name a browser and MCP clients accept over plain HTTP, and curl (which the gateway's HTTP client
uses) resolves `*.localhost` to the loopback of the container without asking Docker's DNS. Keycloak's `hostname-backchannel-dynamic` does not help
either: the gateway asks the issuer URL itself for its metadata and refuses a document that announces another issuer.

With real host names and TLS none of this is needed: give Keycloak its public URL and set `OAUTH_ISSUER` to it.

## What check.sh verifies

1. `POST /mcp` without a token: 401, `WWW-Authenticate: Bearer resource_metadata="…"`, and the metadata document names the realm and the resource.
2. `alice` and `bob` read `/books/1` through the gateway (`read_api_resource`) and get different `actions`.
3. `alice` publishes (`invoke_api_operation`); `bob` is refused.
4. A token whose audience is `bookshop-api` and not `hydra-gateway` is refused by the gateway with 401.
5. The upstream log only holds tokens with `azp` = `hydra-gateway` and `aud` = `bookshop-api`; the SHA-256 of each inbound token is absent from it.
6. The upstream refuses a gateway token sent to it directly, and answers 403 to a publication by `bob` with a properly exchanged token.
7. A token with a broken signature, and one with an edited payload: 401.
8. Keycloak stopped: 503 for a token that still has to be exchanged, no challenge; the gateway recovers when Keycloak is back.
9. A token whose Keycloak session was logged out, not yet expired: 401 with the `invalid_token` challenge. Keycloak refuses its exchange with
   `invalid_request`; the gateway introspects the token, which Keycloak reports inactive.
10. "Standard token exchange" switched off on `hydra-gateway` through the admin API (`admin` / `admin`), then on again: Keycloak refuses the
    exchange with the same `invalid_request`, the token is active, the answer is 503 without a challenge. The same token is served once the switch is back.

Step 8 also expects a caller whose exchanged token is cached to be served while Keycloak is down. That cache is per FrankenPHP worker; the check passes
because sequential requests land on the same worker.

## With a real MCP client

Run on 2026-12-06 against this stack, with the realm as imported. The browser was a real one; nothing was sent to a model.

Both clients below use the pre-registered public client `mcp-client`. Give them the URL exactly as `OAUTH_RESOURCE` spells it
(`http://localhost:28481/mcp`, not `127.0.0.1`): it is the `resource` of the metadata document whatever host the request came by.

**MCP Inspector 2.18.0** (`@modelcontextprotocol/inspector`, TypeScript SDK client 2.4.0), CLI mode:

```console
npx @modelcontextprotocol/inspector@2.18.0 --cli http://localhost:28481/mcp --client-id mcp-client --protocol-era modern --oauth-debug --method tools/list
npx @modelcontextprotocol/inspector@2.18.0 --cli http://localhost:28481/mcp --client-id mcp-client --protocol-era modern \
  --method tools/call --tool-name read_api_resource --tool-arg uri=/books/1
```

The first command gets the 401, reads `/.well-known/oauth-protected-resource/mcp`, then the metadata of the realm
(`/.well-known/oauth-authorization-server/realms/gateway-demo`), and opens the Keycloak login with `code_challenge_method=S256`,
`redirect_uri=http://127.0.0.1:6276/oauth/callback` and `resource=http://localhost:28481/mcp`. After the login as `alice` it received the callback,
got the token and listed the two tools. The second one reuses the stored token: `/books/1` with the `publish` action for `alice`, without it for `bob`.
The Inspector spoke MCP 2026-07-28 (`--protocol-era modern`); with `--protocol-era legacy` and the same token it negotiated 2025-11-25 with a session
and the call succeeded too.

The web UI of the Inspector worked the same way, with the client id in a config file (`npx @modelcontextprotocol/inspector@2.18.0 --web --config inspector.json`):

```json
{"mcpServers": {"gateway-demo": {"type": "http", "url": "http://localhost:28481/mcp", "protocolEra": "modern", "oauth": {"clientId": "mcp-client"}}}}
```

It showed "Connected, MCP 2026-07-28" after the login as `bob`. Its requests to the gateway come from its Node backend, not from the page, so it
needs no `MCP_CORS_ALLOW_ORIGIN`. Tools were not called from the web UI itself, only from the CLI with the token the web UI stored.

**Claude Code 2.1.332**:

```console
claude mcp add --transport http --client-id mcp-client --callback-port 33418 gateway-demo http://localhost:28481/mcp
claude mcp login gateway-demo --no-browser
claude mcp list
```

`--no-browser` prints the authorization URL instead of opening it; the URL was then opened in a browser, which was sent back to
`http://localhost:33418/callback`.

`claude mcp list` says "Needs authentication" before the login and "Connected" after it; the gateway log shows `server/discover` and `tools/list`
in MCP 2026-07-28 with the token. No prompt was sent, so no tool was called through Claude Code.

### What does not work with this realm

A client that registers itself is refused by Keycloak 26.8.2 as imported here:

- Dynamic client registration (what the Inspector does without `--client-id`): 403 `insufficient_scope`,
  "Policy 'Trusted Hosts' rejected request to client-registration service. Details: Host not trusted." Changed through the admin API on the running stack, not in
  `realm.json`, it worked end to end with two changes. First the "Trusted Hosts" policy of anonymous registration: "Host Sending Client Registration
  Request Must Match" off (the request reaches Keycloak from the address of the Docker bridge) and `localhost`, `127.0.0.1`, `github.com` as
  trusted hosts (the redirect URI and the `client_uri` the Inspector declares). Then a client scope carrying the `hydra-gateway` audience mapper,
  made a realm default: without it the registered client gets a token without the gateway audience, and the gateway answers 401 `invalid_token`.
  Keycloak then asks the user for consent on each new client. This is not in `realm.json`: it lets anyone who reaches Keycloak register a client.
- Client ID Metadata Documents: the metadata of the realm does not announce `client_id_metadata_document_supported`, and a URL as `client_id`
  answers "Client not found". With `KC_FEATURES=cimd` (experimental in 26.8.2) the flag is announced; a client policy with the
  `client-id-metadata-document` executor is still needed. Not tried further: Keycloak must fetch the document from an HTTPS URL.

Keycloak ignores the `resource` parameter: the audience comes from the mapper of `mcp-client`, whatever `resource` says, another host included.
With `KC_FEATURES=resource-indicators` (experimental) and the attribute `resource_url` on the `hydra-gateway` client, the token carries
`aud: http://localhost:28481/mcp` and another `resource` is refused with `invalid_target`, but Keycloak then refuses the token exchange and the
introspection of the gateway ("Client is not within the token audience"). The example keeps the feature off.

A client that asks for `scope=offline_access` (the realm announces it in `scopes_supported`) gets the login, then
`400 {"error":"not_allowed","error_description":"Offline tokens not allowed for the user or client"}` at the token endpoint: the two users do not
have the `offline_access` role. Seen with curl; neither client above asked for it.

Not run: the example clients of the TypeScript and Python SDKs (they only register dynamically or with a metadata document), an MCP client
running in a page, and a tool call made by a model. For a page, only this was checked, with `MCP_CORS_ALLOW_ORIGIN=http://127.0.0.1:6274` added to
the gateway for the time of the test: a `fetch` from a page of that origin could read the `WWW-Authenticate` of the 401, and got `tools/list` with a token.
