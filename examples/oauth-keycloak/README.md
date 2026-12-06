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

## Not covered

A real MCP client doing the browser login (authorization code with PKCE) against `mcp-client` has not been run. Only this was checked with curl: the
authorization endpoint shows the login page for `http://localhost:<port>/…` and `http://127.0.0.1:<port>/…` redirect URIs, refuses other hosts, and
refuses a request without `code_challenge_method`.
