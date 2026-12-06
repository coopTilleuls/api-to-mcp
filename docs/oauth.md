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
- It never forwards the caller's token to the API. The caller's token goes to one place besides the gateway: the `subject_token` of the exchange
  request, at the token endpoint of its own issuer.
- Token exchange is the only way it calls the API as the user. `UPSTREAM_AUTH=none` sends no credential at all. There is no table of user credentials
  and no identity header.
- It defines no scopes and no permissions. What a token may do is decided by your authorization server (what it puts in the exchanged token) and by
  your API (what it allows that token). The gateway shows each user the operations the API offers to that user.
- It keeps exchanged tokens in the memory of each worker only, never longer than the caller's token is valid.

## Environment variables

| Variable | Required | Meaning |
| --- | --- | --- |
| `GATEWAY_AUTH` | yes | `oauth`. (`none` and `static` are the other modes; empty means `static` when `UPSTREAM_CREDENTIALS` holds something, else `none`.) |
| `OAUTH_ISSUER` | yes | Issuer URL of the authorization server, exactly as in the `iss` of its tokens, e.g. `https://idp.example.com/realms/demo`. The gateway fetches `<issuer>/.well-known/openid-configuration` from it, so it must be reachable from the gateway under that very URL. |
| `OAUTH_RESOURCE` | yes | URL of the MCP endpoint as clients reach it, e.g. `https://gateway.example.com/mcp`. Served as is in the metadata document. |
| `OAUTH_AUDIENCE` | no | Accepted values of `aud`, comma separated. Empty: `OAUTH_RESOURCE`. With Keycloak: the client id of the gateway. |
| `OAUTH_JWT_ALGORITHMS` | no | Accepted signature algorithms, default `RS256,ES256`. Asymmetric only. |
| `OAUTH_REQUIRED_CLAIMS` | no | JSON map of claims every token must carry, default `{}`. Not tested here. |
| `UPSTREAM_AUTH` | yes | `exchange`, or `none` to send no credential to the API. |
| `OAUTH_CLIENT_ID` | with `exchange` | The client the gateway is at the authorization server. |
| `OAUTH_CLIENT_SECRET` | with `exchange` | Its secret. Sent as HTTP Basic to the token endpoint only. |
| `UPSTREAM_AUDIENCE` | with `exchange`, or `UPSTREAM_RESOURCE` | Who the exchanged token is for (`audience` parameter). With Keycloak: the client id of the API. |
| `UPSTREAM_RESOURCE` | with `exchange`, or `UPSTREAM_AUDIENCE` | URI of the API (`resource` parameter, RFC 8707), for servers that target tokens by URI. Keycloak ignores it: leave empty. |
| `UPSTREAM_SCOPE` | no | Scopes asked for the exchanged token, space separated. Not tested here. |
| `OAUTH_TOKEN_ENDPOINT` | no | Token endpoint, when it is not the one of the discovery document. Not tested here. |
| `HYDRA_API_BASE_URL` | yes | Your API. Not specific to OAuth. |

`UPSTREAM_CREDENTIALS` must stay empty in `oauth` mode. Keep the Symfony profiler off: it would store the exchange request, which holds the
client secret and the caller's token.

## Keycloak, step by step

This is the realm of `examples/oauth-keycloak/keycloak/realm.json`, which is what was tested. The labels are those of the Keycloak 26 admin
console; the console itself was not clicked through in this run, the realm was imported.

1. **A client for your API**, e.g. `bookshop-api`. *Clients → Create client*, Client authentication on, every authentication flow unchecked.
   It never logs anyone in. It exists so that tokens can name the API in `aud`, and your API must accept that audience and no other.
2. **A client for the gateway**, e.g. `hydra-gateway`. Client authentication on; under *Authentication flow* uncheck everything and check
   **Standard Token Exchange**. Copy the secret from the *Credentials* tab: these are `OAUTH_CLIENT_ID` and `OAUTH_CLIENT_SECRET`.
   Without the switch Keycloak refuses the exchange (`invalid_request`, "Standard token exchange is not enabled for the requested client").
3. **Let the gateway ask for the API's audience.** On `hydra-gateway`: *Client scopes → hydra-gateway-dedicated → Add mapper → By configuration →
   Audience*, *Included Client Audience* = `bookshop-api`, *Add to access token* on.
   Keycloak only lets the `audience` parameter pick among the audiences the requesting client could get anyway. Without this mapper the exchange
   is refused (`invalid_request`, "Requested audience not available").
4. **Leave "Full scope allowed" on for the gateway client** (*Client scopes → hydra-gateway-dedicated → Scope*), or grant it the roles your API reads.
   The claims of the exchanged token are computed for the gateway client: with full scope the realm roles of the user are in `realm_access.roles`,
   and that is how the API of the example tells an admin from a user. With it off and no role granted, the exchanged token had no `realm_access` at all.
5. **A client for MCP clients**, e.g. `mcp-client`. Client authentication off (public), Standard flow only, Valid redirect URIs
   `http://localhost:*` and `http://127.0.0.1:*` for local MCP clients, *Advanced → Proof Key for Code Exchange Code Challenge Method* = `S256`.
6. **Put the gateway in the audience of its tokens.** On `mcp-client`: *Client scopes → mcp-client-dedicated → Add mapper → By configuration →
   Audience*, *Included Client Audience* = `hydra-gateway`.
   Two reasons. The gateway refuses a token that does not name it (`OAUTH_AUDIENCE=hydra-gateway`). And Keycloak refuses an exchange requested by
   a client that is not in the `aud` of the subject token (`access_denied`, "Client is not within the token audience").
7. **Configure the gateway**:

   ```dotenv
   GATEWAY_AUTH=oauth
   OAUTH_ISSUER=https://idp.example.com/realms/demo
   OAUTH_RESOURCE=https://gateway.example.com/mcp
   OAUTH_AUDIENCE=hydra-gateway
   UPSTREAM_AUTH=exchange
   OAUTH_CLIENT_ID=hydra-gateway
   OAUTH_CLIENT_SECRET=…
   UPSTREAM_AUDIENCE=bookshop-api
   ```

What the exchanged token looked like: `aud` = `bookshop-api`, `azp` = `hydra-gateway`, same `sub` as the caller's token, `realm_access.roles` of the
user, a lifetime of its own (300 s, the realm's access token lifespan). The caller's token had `aud` = `hydra-gateway` and `azp` = the client the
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
| `401`, `WWW-Authenticate: Bearer error="invalid_token", resource_metadata="…"` | The token was refused: bad signature, edited payload, wrong issuer, expired, or `aud` does not hold one of `OAUTH_AUDIENCE` (typically the audience mapper of step 6 is missing). The reason is logged as a notice ("Refused an access token."), which the production log configuration of the example does not print. |
| `503`, empty body | The keys of the issuer could not be fetched to validate the token (identity provider down or unreachable from the gateway under `OAUTH_ISSUER`). Keys are cached for an hour, so this shows after a restart or a key rotation. |
| `503`, `{"error": "temporarily_unavailable", "error_description": …}` | The token is valid but no token could be obtained for the API: token endpoint unreachable, or the authorization server refused the exchange (wrong client secret, token exchange not enabled, audience not available, gateway client not in `aud`). The description carries the OAuth error code, e.g. `The authorization server refused the token exchange: "invalid_request" (HTTP 400).`; the gateway log has an error line "No token could be obtained for the upstream API.". A 503 is not a challenge: the client is not asked to log in again, which would not help. |
| `200` with a tool result marked `isError` | The API refused the request, or does not offer that action to this user. That is the API's decision, reported as a tool result. |

At boot, a contradictory configuration stops the application with a message that names the variable, for example:

- `GATEWAY_AUTH=oauth needs the authorization server: set OAUTH_ISSUER …`
- `UPSTREAM_AUTH=exchange needs the secret of that client: set OAUTH_CLIENT_SECRET.`
- `OAUTH_CLIENT_ID, … is set but no token exchange is configured and it would not be used: set UPSTREAM_AUTH=exchange …`
- `UPSTREAM_AUTH=exchange trades the token of an OAuth caller, and the gateway runs in "static" mode …`

These four were produced with `bin/console` inside the container. How a FrankenPHP worker reports them over HTTP was not tested.

## Known limits

- **A token Keycloak no longer accepts, but that is not expired, gets 503 and not 401.** Example: the user's session was logged out. The token still
  verifies at the gateway; Keycloak refuses the exchange with `invalid_request` ("Invalid token"), the code RFC 8693 §2.2.2 gives for an invalid
  subject token, and also the code Keycloak gives for a misconfigured request ("Requested audience not available"). The gateway only turns
  `invalid_grant` and `invalid_token` into a 401, so this case is reported as 503 until the token expires. Open decision, not a setting.
- The same applies, by the gateway's 30 s clock tolerance, to a token that expired a few seconds ago (not tested).
- Exchanged tokens are cached per worker. A request served by another worker exchanges again; while the authorization server is down, a caller may
  be served by one worker and get 503 from another.
- Token expiry against a real Keycloak was not tested (it is covered by the unit tests); broken signature and edited payload were.

## Development and CI: the static table

`GATEWAY_AUTH=static` with `UPSTREAM_CREDENTIALS='{"gw-admin": "Bearer upstream-admin"}'` maps a fixed gateway bearer token to the `Authorization` value sent to the API.
No authorization server is involved; it is meant for development, CI and evaluation, not for users.
It was not exercised in this run (it is covered by the functional tests) and cannot be combined with `oauth`.
