# OAuth

For a backend engineer who has an API and an identity provider, and wants MCP clients to call the API through the gateway as the logged-in user.

Everything below was run against Keycloak 26.8.2 with `examples/oauth-keycloak` (2026-12-06), unless a line says "not tested".

## What the gateway does

- With `GATEWAY_AUTH=oauth` the MCP endpoint (`/mcp`) is an OAuth resource server. It accepts a JWT access token in `Authorization: Bearer`, checks its
  signature against the keys the issuer publishes, then `iss`, `exp` and `aud`. Anything else gets a 401 that tells the client where to log in
  (`WWW-Authenticate: Bearer resource_metadata="…"`, RFC 9728). The metadata document is served at `/.well-known/oauth-protected-resource/mcp`
  and at `/.well-known/oauth-protected-resource`.
- With `UPSTREAM_AUTH=exchange` the gateway trades the caller's token at the authorization server for a token of your API (RFC 8693 token exchange)
  and calls the API with that one. The API sees a token issued for it, in the name of the user, requested by the gateway.

## What it does not do

- It is not an authorization server: no login page, no client registration, no token issued. MCP clients log in at your identity provider.
- It never forwards the caller's token to the API. The caller's token goes to one place besides the gateway, its own issuer: as the `subject_token`
  of the exchange request at the token endpoint and, when that exchange is refused with `invalid_request`, as the `token` of an introspection
  request (see [Errors](#errors)).
- Token exchange is the only way it calls the API as the user. `UPSTREAM_AUTH=none` sends no credential at all. There is no table of user credentials
  and no identity header.
- It defines no scopes and no permissions. What a token may do is decided by your authorization server (what it puts in the exchanged token) and by
  your API (what it allows that token). The gateway shows each user the operations the API offers to that user.
- It keeps exchanged tokens in the memory of each worker only, never longer than the caller's token is valid.

## Environment variables

| Variable | Setting | Required | Meaning |
| --- | --- | --- | --- |
| `GATEWAY_AUTH` | `auth.mode` | yes | `oauth`. (`none` and `static` are the other modes; empty means `static` when `UPSTREAM_CREDENTIALS` holds something, else `none`.) |
| `OAUTH_ISSUER` | `auth.oauth.issuer` | yes | Issuer URL of the authorization server, exactly as in the `iss` of its tokens, e.g. `https://idp.example.com/realms/demo`. The gateway fetches `<issuer>/.well-known/openid-configuration` from it, so it must be reachable from the gateway under that very URL. |
| `OAUTH_RESOURCE` | `auth.oauth.resource` | yes | URL of the MCP endpoint as clients reach it, e.g. `https://gateway.example.com/mcp`. Served as is in the metadata document. |
| `OAUTH_AUDIENCE` | `auth.oauth.audiences` | no | Accepted values of `aud`, comma separated. Empty: `OAUTH_RESOURCE`. With Keycloak: the client id of the gateway. |
| `OAUTH_JWT_ALGORITHMS` | `auth.oauth.jwt_algorithms` | no | Accepted signature algorithms, default `RS256,ES256`. Asymmetric only. |
| `OAUTH_REQUIRED_CLAIMS` | `auth.oauth.required_claims` | no | JSON map of claims every token must carry, default `{}`. Not tested here. |
| `UPSTREAM_AUTH` | `auth.upstream.mode` | yes | `exchange`, or `none` to send no credential to the API. |
| `OAUTH_CLIENT_ID` | `auth.upstream.exchange.client_id` | with `exchange` | The client the gateway is at the authorization server. |
| `OAUTH_CLIENT_SECRET` | `auth.upstream.exchange.client_secret` | with `exchange` | Its secret. Sent as HTTP Basic to the token endpoint only. |
| `UPSTREAM_AUDIENCE` | `auth.upstream.exchange.audience` | with `exchange`, or `UPSTREAM_RESOURCE` | Who the exchanged token is for (`audience` parameter). With Keycloak: the client id of the API. |
| `UPSTREAM_RESOURCE` | `auth.upstream.exchange.resource` | with `exchange`, or `UPSTREAM_AUDIENCE` | URI of the API (`resource` parameter, RFC 8707), for servers that target tokens by URI. Keycloak ignores it: leave empty. |
| `UPSTREAM_SCOPE` | `auth.upstream.exchange.scope` | no | Scopes asked for the exchanged token, space separated. Not tested here. |
| `OAUTH_TOKEN_ENDPOINT` | `auth.upstream.exchange.token_endpoint` | no | Token endpoint, when it is not the one of the discovery document. Not tested here. |
| `OAUTH_INTROSPECTION_ENDPOINT` | `auth.upstream.exchange.introspection_endpoint` | no | Introspection endpoint (RFC 7662), when it is not the `introspection_endpoint` of the discovery document. Only with `exchange`; `https` when the issuer is. Not tested against Keycloak, which was run with the discovered one. |
| `MCP_ALLOWED_HOSTS` | `mcp.allowed_hosts` | no | Host names, comma separated, without scheme or port, the endpoint may be reached under, besides `localhost`, `127.0.0.1` and `[::1]`. The host of `OAUTH_RESOURCE` is always accepted, so it is only needed for another name (a second domain, an internal one). |
| `UPSTREAM_BASE_URL` | `upstream.base_url` | yes | Your API. Not specific to OAuth. |

`UPSTREAM_CREDENTIALS` must stay empty in `oauth` mode. Keep the Symfony profiler off: it would store the exchange request, which holds the
client secret and the caller's token.

## Keycloak, step by step

This is the realm of `examples/oauth-keycloak/keycloak/realm.json`, which is what was tested. The labels are those of the Keycloak 26 admin
console; the console itself was not clicked through in this run, the realm was imported.

1. **A client for your API**, e.g. `bookshop-api`. *Clients → Create client*, Client authentication on, every authentication flow unchecked.
   It never logs anyone in. It exists so that tokens can name the API in `aud`, and your API must accept that audience and no other.
2. **A client for the gateway**, e.g. `mcp-gateway`. Client authentication on; under *Authentication flow* uncheck everything and check
   **Standard Token Exchange**. Copy the secret from the *Credentials* tab: these are `OAUTH_CLIENT_ID` and `OAUTH_CLIENT_SECRET`.
   Without the switch Keycloak refuses the exchange (`invalid_request`, "Standard token exchange is not enabled for the requested client").
   Nothing more is needed for the introspection of [Errors](#errors): Keycloak lets a confidential client introspect with its id and secret.
3. **Let the gateway ask for the API's audience.** On `mcp-gateway`: *Client scopes → mcp-gateway-dedicated → Add mapper → By configuration →
   Audience*, *Included Client Audience* = `bookshop-api`, *Add to access token* on.
   Keycloak only lets the `audience` parameter pick among the audiences the requesting client could get anyway. Without this mapper the exchange
   is refused (`invalid_request`, "Requested audience not available").
4. **Leave "Full scope allowed" on for the gateway client** (*Client scopes → mcp-gateway-dedicated → Scope*), or grant it the roles your API reads.
   The claims of the exchanged token are computed for the gateway client: with full scope the realm roles of the user are in `realm_access.roles`,
   and that is how the API of the example tells an admin from a user. With it off and no role granted, the exchanged token had no `realm_access` at all.
5. **A client for MCP clients**, e.g. `mcp-client`. Client authentication off (public), Standard flow only, Valid redirect URIs
   `http://localhost:*` and `http://127.0.0.1:*` for local MCP clients, *Advanced → Proof Key for Code Exchange Code Challenge Method* = `S256`.
6. **Put the gateway in the audience of its tokens.** On `mcp-client`: *Client scopes → mcp-client-dedicated → Add mapper → By configuration →
   Audience*, *Included Client Audience* = `mcp-gateway`.
   Two reasons. The gateway refuses a token that does not name it (`OAUTH_AUDIENCE=mcp-gateway`). And Keycloak refuses an exchange requested by
   a client that is not in the `aud` of the subject token (`access_denied`, "Client is not within the token audience").
7. **Configure the gateway**:

   ```dotenv
   GATEWAY_AUTH=oauth
   OAUTH_ISSUER=https://idp.example.com/realms/demo
   OAUTH_RESOURCE=https://gateway.example.com/mcp
   OAUTH_AUDIENCE=mcp-gateway
   UPSTREAM_AUTH=exchange
   OAUTH_CLIENT_ID=mcp-gateway
   OAUTH_CLIENT_SECRET=…
   UPSTREAM_AUDIENCE=bookshop-api
   ```

What the exchanged token looked like: `aud` = `bookshop-api`, `azp` = `mcp-gateway`, same `sub` as the caller's token, `realm_access.roles` of the
user, a lifetime of its own (300 s, the realm's access token lifespan). The caller's token had `aud` = `mcp-gateway` and `azp` = the client the
user logged in with.

Other things observed on Keycloak 26.8.2:

- The client id and secret in the Basic header are form-urlencoded before base64, as RFC 6749 §2.3.1 says and as the gateway does. Keycloak decodes
  them: a secret with `+`, `/`, `=`, `%` or a space works.
- `resource` in the exchange request is accepted and ignored. With `UPSTREAM_RESOURCE` alone the token carries every audience the gateway client can get.
- An `audience` that is no client of the realm: `invalid_client`, "Audience not found". A wrong client secret: `unauthorized_client`, HTTP 401.
  Both surface as a 503 of the gateway (see below).

Not tested: a real MCP client going through the browser login; clients created through Keycloak's dynamic client registration (they would not have
the audience mapper of step 6); the `resource` parameter MCP clients send to the authorization endpoint (Keycloak showed the login page with it, what
it does with it afterwards was not looked at).

## No identity provider yet

`examples/oauth-keycloak` starts a Keycloak with the realm above, a small API that validates tokens, and the gateway between them:

```console
cd examples/oauth-keycloak
docker compose up -d --build --wait
./check.sh
```

Its README lists the clients, the two users and what the check verifies. It is a demonstration (dev mode, plain HTTP, example secrets), not a deployment.

## Other providers

The gateway speaks specifications only: JWT access tokens with keys published through OpenID Connect discovery (or RFC 8414 metadata), RFC 9728,
and RFC 8693 for the call to your API. It has been run against Keycloak and nothing else. A provider that issues JWT access tokens can be used for
`GATEWAY_AUTH=oauth`; calling your API as the user also needs the provider to implement RFC 8693 token exchange for a confidential client
authenticated with HTTP Basic. A provider without it cannot be used for per-user upstream calls: the gateway then runs with `UPSTREAM_AUTH=none`
and sends no credential, which only fits a public API.

## Errors

| What the MCP client gets | Meaning |
| --- | --- |
| `401`, `WWW-Authenticate: Bearer resource_metadata="…"` | No token. The client reads the metadata document and sends the user to the authorization server. |
| `401`, `WWW-Authenticate: Bearer error="invalid_token", resource_metadata="…"` | The token was refused: bad signature, edited payload, wrong issuer, expired, or `aud` does not hold one of `OAUTH_AUDIENCE` (typically the audience mapper of step 6 is missing). The reason is logged as a notice ("Refused an access token."), which the production log configuration of the example does not print. Or the token verifies but the authorization server no longer accepts it (session logged out): see below. |
| `503`, empty body | The keys of the issuer could not be fetched to validate the token (identity provider down or unreachable from the gateway under `OAUTH_ISSUER`). Keys are cached for an hour, so this shows after a restart or a key rotation. |
| `503`, `{"error": "temporarily_unavailable", "error_description": …}` | The token is valid but no token could be obtained for the API: token endpoint unreachable, or the authorization server refused the exchange (wrong client secret, token exchange not enabled, audience not available, gateway client not in `aud`). The description carries the OAuth error code, e.g. `The authorization server refused the token exchange: "invalid_request" (HTTP 400).`; the gateway log has an error line "No token could be obtained for the upstream API.". A 503 is not a challenge: the client is not asked to log in again, which would not help. |
| `200` with a tool result marked `isError` | The API refused the request, or does not offer that action to this user. That is the API's decision, reported as a tool result. |

Keycloak refuses the exchange of a token it no longer accepts (session logged out) with `invalid_request`, the code RFC 8693 §2.2.2 prescribes, and
gives the same code to a configuration fault ("Requested audience not available", "Standard token exchange is not enabled…"). On that code, and on
no other, the gateway asks the introspection endpoint of the issuer (RFC 7662; `introspection_endpoint` of the discovery document, or
`OAUTH_INTROSPECTION_ENDPOINT`) whether the caller's token is active, authenticated with `OAUTH_CLIENT_ID` and `OAUTH_CLIENT_SECRET` as HTTP Basic.
`"active": false` gives the 401 with the challenge, like `invalid_grant` and `invalid_token` do without introspection; `"active": true` gives the 503.
So does any doubt: no introspection endpoint, endpoint unreachable, gateway client refused, an answer without a boolean `active`. The provider must
therefore let the gateway client introspect; a provider that does not keeps the 503 for a logged-out session. The result is not cached, and the
answer of the introspection endpoint is neither logged nor returned.
Against Keycloak, `check.sh` ran the logged-out session (401) and token exchange switched off on the gateway client (503); the cases of doubt are
covered by the tests only.

At boot, a contradictory configuration stops the application with a message that names the setting (`config/packages/api_to_mcp.yaml` maps each variable to it), for example:

- `api_to_mcp.auth.mode=oauth needs the authorization server: set api_to_mcp.auth.oauth.issuer …`
- `api_to_mcp.auth.upstream.mode=exchange needs the secret of that client: set api_to_mcp.auth.upstream.exchange.client_secret.`
- `api_to_mcp.auth.upstream.exchange.client_id, … is set but no token exchange is configured and it would not be used: set api_to_mcp.auth.upstream.mode=exchange …`
- `api_to_mcp.auth.upstream.mode=exchange trades the token of an OAuth caller, and the gateway runs in "static" mode …`

These four were produced with `bin/console` inside the container, when they still named the variables. How a FrankenPHP worker reports them over HTTP was not tested.

## Host header

The MCP transport answers `403 Forbidden: Invalid Host header.` to a request whose `Host` is not `localhost`, `127.0.0.1` or `[::1]` (DNS rebinding protection). In `oauth` mode the host of `OAUTH_RESOURCE` is accepted too, so a correctly configured deployment needs nothing more.
`MCP_ALLOWED_HOSTS` adds other names, comma separated, host name only: an entry with a scheme, a port, a path or `*` stops the boot with a message. The protection cannot be turned off, and the local names stay accepted for health checks.
The port of the request is ignored. Behind a proxy, the `Host` header it forwards must be the public one (or a listed one). Tested with the functional tests only.

## Browser-based clients

A script served from another origin cannot use the MCP endpoint unless that origin is named in `MCP_CORS_ALLOW_ORIGIN`: a comma-separated list of exact origins (`https://app.example.com`), or `*` for any. Empty, the default, sends no CORS grant.
When set, the preflight (`OPTIONS` with `Origin` and `Access-Control-Request-Method`) of a listed origin is answered `204` without a token, with the methods and headers of the MCP transport and `Access-Control-Max-Age: 600`.
Every other answer to a listed origin (200, 401, 403, 503) carries `Access-Control-Allow-Origin` with that origin and `Vary: Origin`, and exposes `WWW-Authenticate`; an origin outside the list gets no grant and its preflight the usual 401.
`Access-Control-Allow-Credentials` is never sent: the bearer token travels in `Authorization`, not in a cookie. Not tested in a browser, only by the functional tests.

## Known limits

- A token that expired a few seconds ago passes the gateway's 30 s clock tolerance and is refused at the exchange. What Keycloak answers then, and so
  whether the client gets the 401 through the introspection above, was not tested.
- A caller whose exchanged token is still cached is served until that token expires, even after the session was logged out: nothing is exchanged or
  introspected while the cache answers. Not tested against Keycloak; it follows from the cache.
- An exchanged token without `expires_in` is not cached: it is used for the MCP request it was issued in and exchanged again for the next one.
  Covered by the tests only: the exchanged tokens of Keycloak carried a lifetime.
- Token expiry against a real Keycloak was not tested (it is covered by the unit tests); broken signature and edited payload were.

The cache of exchanged tokens lives in the memory of each PHP worker: it is never written to disk and never shared between workers or containers.
Each worker therefore does its own exchange for a given caller token, a restart empties the cache, and while the authorization server is down a
caller may be served by one worker and get 503 from another. This is deliberate: there is no token store to protect. The price is one exchange per
worker, per caller token, per lifetime of the exchanged token (shortened to the caller token's own expiry, minus 30 s); a worker keeps at most 4096
of them and exchanges again for the ones it dropped. Without FrankenPHP's worker mode the memory lasts one request, so every request exchanges.

## Development and CI: the static table

`GATEWAY_AUTH=static` with `UPSTREAM_CREDENTIALS='{"gw-admin": "Bearer upstream-admin"}'` maps a fixed gateway bearer token to the `Authorization` value sent to the API.
No authorization server is involved; it is meant for development, CI and evaluation, not for users.
It was not exercised in this run (it is covered by the functional tests) and cannot be combined with `oauth`.
