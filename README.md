# api-to-mcp

api-to-mcp is an [MCP](https://modelcontextprotocol.io) gateway you put in front of one HTTP API: it turns what the API already says about itself
(Hydra, HAL-FORMS, HAL, OpenAPI, JSON:API) into two MCP tools.

A generated MCP server gives an agent one tool per endpoint, written once from a specification and kept in sync by hand or by a build step.
api-to-mcp gives it two tools, whatever the size of the API. Each read returns the resource together with the operations and actions that resource
offers at that moment and, when the API says so, the reason another one is not available. There is nothing to declare: the list comes from
the API's own responses, so it changes when the API does.

It is unreleased, and how much an agent learns depends on the format your API speaks: see
[Does it work with my API?](#does-it-work-with-my-api) and [Status and limits](#status-and-limits).

## Quick start

You need Docker with Compose, and an API the container can reach. From a fresh clone it takes one command:

```console
UPSTREAM_BASE_URL=https://api.example.com docker compose up -d
```

- `UPSTREAM_BASE_URL` is your API. `compose.yaml` passes it, and `UPSTREAM_ACCEPT` to pin a format, to the container when set in your shell
  or in `.env`; otherwise the default of `.env` applies.
- Clients older than MCP 2026-07-28 get the two tools too. `MCP_LEGACY_DISCOVERY_MODE` selects another mode (see
  [Status and limits](#status-and-limits)).
- The first start builds the image and runs `composer install` in the container; `docker compose logs -f php` shows when it is ready.

The MCP endpoint is `POST /mcp`, served at `https://localhost/mcp` with a certificate your client will not trust. For plain HTTP, start with
`SERVER_NAME=:80`: the endpoint is then `http://localhost/mcp`. `HTTP_PORT`, `HTTPS_PORT` and `HTTP3_PORT` move the published ports.

Point an MCP client at that URL as a remote (HTTP) server. To check it without a client, this is the request the functional tests send:

```console
curl -k https://localhost/mcp \
  -H 'Content-Type: application/json' -H 'Accept: application/json, text/event-stream' \
  -H 'MCP-Protocol-Version: 2026-07-28' -H 'MCP-Method: tools/list' \
  -d '{"jsonrpc":"2.0","id":1,"method":"tools/list","params":{"_meta":{"io.modelcontextprotocol/protocolVersion":"2026-07-28","io.modelcontextprotocol/clientCapabilities":{},"io.modelcontextprotocol/clientInfo":{"name":"curl","version":"1"}}}}'
```

This is a development stack: `.env.dev` turns off the verification of the API's certificate, and no authentication is configured.
For a deployment, build the `frankenphp_prod` target of the `Dockerfile` and give the container its settings as environment variables;
[`examples/oauth-keycloak/compose.yaml`](examples/oauth-keycloak/compose.yaml) is a complete one.

No API or identity provider at hand? [`examples/oauth-keycloak`](examples/oauth-keycloak/README.md) starts a small API, Keycloak and the
gateway, and `check.sh` walks through the whole flow:

```console
cd examples/oauth-keycloak
docker compose up -d --build --wait
./check.sh
```

## Does it work with my API?

| Your API answers | What an agent sees on each resource | |
| --- | --- | --- |
| Hydra (JSON-LD) | Operations of its class from the API documentation, replaced by the resource's own `hydra:operation` when it has any; `hydra:search` as the `GET` operation; schema.org `potentialAction` as named actions. An action listed without a target is shown as unavailable, with the API's reason. | ready |
| HAL-FORMS | Links, and one action per template. A template absent from the answer is an action the resource does not offer; the format has no way to say why. | ready |
| HAL | Links. HAL names no methods, so the gateway asks `OPTIONS` what the resource and its links allow. | works |
| OpenAPI (plain JSON) | The operations of the matching path, its write sub-paths as actions, links built from sub-paths, collection members and OpenAPI links. | works, blind |
| JSON:API | Links of the document. Operations come from an OpenAPI document next to it; without one, only the read. | works, blind |

"Blind" means the list does not depend on the state of the resource or on who is asking: every operation of the path is always offered, and
the agent finds out that one is refused by calling it.

The format is negotiated: the gateway asks for every media type it reads, the ones that describe the current state first, and the
`Content-Type` of the answer decides. Set `UPSTREAM_ACCEPT` to pin one. An OpenAPI document is found through a `Link: rel="service-desc"`
header, or given with `OPENAPI_DOCUMENT_URL`.

## The two tools

```
read_api_resource(uri)
invoke_api_operation(uri, method | action, payload)
```

`read_api_resource` returns the resource and what can be done with it. This is the answer for a draft book on a Hydra API that lists a
`publish` action without a target (from `tests/Functional/McpEndpointTest.php`, the body of the resource shortened):

```json
{
    "resource": { "@id": "/books/42", "@type": "Book", "status": "draft" },
    "operations": [
        { "method": "GET", "uri": "/books/42", "title": "getBook", "description": "getBook", "inputSchema": { "type": "object", "properties": [] } }
    ],
    "actions": [
        { "action": "publish", "available": false, "reason": "This book cannot be published." }
    ]
}
```

A collection also carries `memberOperations`, and a resource that points elsewhere carries `links` (`rel`, `uri`). An available action has a
`description` and the JSON Schema of its payload (`inputSchema`).

`invoke_api_operation` reads the resource again, then refuses, without sending anything else to the API:

- a call with both `method` and `action`, or neither;
- a method that is not one of the operations the resource lists;
- an action the resource does not offer right now, with the reason when the API gave one;
- a payload that does not match the `inputSchema` of the operation or action.

Both tools only call `UPSTREAM_BASE_URL`: a URI on another scheme, host or port is refused before any request.

## Authentication

- `GATEWAY_AUTH=oauth`: the endpoint is an OAuth 2.1 resource server. It checks the caller's JWT and never forwards it. With
  `UPSTREAM_AUTH=exchange` it trades it at the authorization server for a token of your API (RFC 8693) and calls the API with that one.
- It was run against Keycloak only. Setup, variables and error cases: [`docs/oauth.md`](docs/oauth.md).
- `GATEWAY_AUTH=static` maps gateway bearer tokens to upstream `Authorization` values (`UPSTREAM_CREDENTIALS`). It is for development and
  tests. With neither, no credential is sent to the API.

## Configuration

Environment variables. Defaults are those of `.env` and `config/packages/api_to_mcp.yaml`.

| Variable | Default | Meaning |
| --- | --- | --- |
| `UPSTREAM_BASE_URL` | required | The API. Requests to any other origin are refused. |
| `UPSTREAM_ACCEPT` | empty (negotiate) | `Accept` header sent to the API, to pin a format: `application/ld+json`, `application/prs.hal-forms+json`, `application/json`, `application/vnd.api+json`. |
| `OPENAPI_DOCUMENT_URL` | empty | OpenAPI document to use when the API's answers do not link one. |
| `UPSTREAM_TLS_VERIFY` | `true` | `false` only for a local API with a self-signed certificate (`.env.dev` and `.env.test` set it). |
| `MCP_LEGACY_DISCOVERY_MODE` | `static` | What clients older than MCP 2026-07-28 get: `static` (the two tools), or `dynamic`, `groups`, `flat`. Newer clients always get `static`. |
| `MCP_ALLOWED_HOSTS` | empty | Host names the endpoint may be reached under, comma separated, besides `localhost`, `127.0.0.1` and `[::1]`. Under any other host every request is answered 403, unless `OAUTH_RESOURCE` names that host. |
| `MCP_CORS_ALLOW_ORIGIN` | empty (no CORS) | Origins a browser-based client may call from, comma separated and exact, or `*`. |
| `GATEWAY_AUTH` | empty | `none`, `static` or `oauth`. Empty: `static` when `UPSTREAM_CREDENTIALS` holds something, else `none`. |
| `UPSTREAM_CREDENTIALS` | `{}` | JSON map of gateway bearer token to upstream `Authorization` value, for `static`. |
| `OAUTH_*`, `UPSTREAM_AUTH`, `UPSTREAM_AUDIENCE`, … | | See [`docs/oauth.md`](docs/oauth.md). |

Every setting is documented in [`config/packages/api_to_mcp.yaml`](config/packages/api_to_mcp.yaml). A wrong combination of the
authentication settings stops the application at boot, and so does a variable still set under a former name (`HYDRA_API_BASE_URL`,
`HYDRA_LEGACY_DISCOVERY`).

## In another Symfony application

The gateway is a bundle, [`bundle/`](bundle/) (`tilia/api-to-mcp-bundle`, namespace `ApiToMcp\`); this repository's application only maps
the variables above to its configuration. The bundle needs FrameworkBundle, SecurityBundle, ApiPlatformBundle and McpBundle, and serves the
`default` MCP server:

```yaml
# config/packages/api_to_mcp.yaml (every key but upstream.base_url is optional)
api_to_mcp:
    upstream:
        base_url: 'https://api.example.com'
        accept: ''                      # pin a format, e.g. application/ld+json
        openapi_document_url: ''
        tls_verify: true
    mcp:
        path: /mcp
        legacy_discovery_mode: static   # static, dynamic, groups or flat
        allowed_hosts: []               # besides localhost, 127.0.0.1 and [::1]
        cors_allow_origins: []
        instructions: {}                # static, dynamic, groups: defaults in bundle/config/instructions/
    auth:
        mode: ''                        # none, static or oauth; empty: static when static_credentials is set
        static_credentials: {}          # gateway token => upstream Authorization value
        oauth:
            issuer: ''
            resource: ''
            audiences: []
            jwt_algorithms: [RS256, ES256]
            required_claims: {}
        upstream:
            mode: ''                    # oauth mode: none or exchange
            exchange: { client_id: '', client_secret: '', audience: '', resource: '', scope: '', token_endpoint: '', introspection_endpoint: '' }
```

A list or a map may come from one variable: `allowed_hosts: '%env(csv:MCP_ALLOWED_HOSTS)%'`, `static_credentials: '%env(json:UPSTREAM_CREDENTIALS)%'`.
The bundle sets the `upstream.client` scoped HTTP client, and the path and instructions of the `default` MCP server. The application imports
the routes of the OAuth metadata (`@ApiToMcpBundle/config/routes.php`) and declares the firewall of the oauth mode: copy
[`config/packages/security.yaml`](config/packages/security.yaml).

## Status and limits

- Unreleased: no version has been tagged, and names may still change.
- One API per deployment. There is no multi-tenant mode.
- OAuth was run against Keycloak 26.8.2 and no other authorization server.
- With OpenAPI and JSON:API the agent is told what exists, not what is allowed now (see "blind" above).
- The two tools are the supported mode. `dynamic`, `groups` and `flat` are earlier designs kept for comparison, and they only read Hydra.
- No notification bus is configured: a `subscriptions/listen` request (2026-07-28) is acknowledged and completed at once, nothing is ever
  published on it.
- `symfony/mcp-bundle` is pinned at `dev-main#868f7bc`: no tag of the bundle requires `mcp/sdk ^0.10` yet (v1.0.0-BETA1 and v0.15.0
  still require `^0.9`). `api-platform/core` is required at `5.0.x-dev`, the branch that supports `mcp/sdk ^0.10`.

## Development

PHP 8.4 or later and Composer; Node for the evaluation harness.

```console
composer install
vendor/bin/php-cs-fixer fix                          # coding standard
bin/console cache:warmup --env=test                  # the container PHPStan reads
vendor/bin/phpstan analyse                           # level 6, bundle/ and the application
vendor/bin/phpunit bundle/tests/Mcp/QueryStringTest.php  # one test file
composer reinstall tilia/api-to-mcp-bundle           # after editing bundle/: vendor/ holds a copy of it
vendor/bin/phpunit --exclude-group live              # everything that needs no API
node --test "eval/**/*.test.mjs"                     # the evaluation harness's own tests
```

The bundle is required through a path repository that copies it into `vendor/` instead of linking it (the Docker image and the static binary
need real files), so the autoloader reads `vendor/tilia/api-to-mcp-bundle/src`, not `bundle/src`: run `composer reinstall
tilia/api-to-mcp-bundle` after a change to `bundle/`, or the tests run the previous code. Unit tests of the bundle are in `bundle/tests`, tests
that boot the application in `tests/`. CI also installs the bundle alone, at its highest and lowest dependencies.

The 12 tests of the group `live` (in `tests/Functional/McpEndpointTest.php`) read and write a running demo API at `https://localhost`: the
`gateway-eval` branch of `soyuka/demo`, with its fixtures loaded. CI (`.github/workflows/ci.yml`) starts it and runs them on every push,
along with the commands above and the Keycloak example.

`eval/` holds a harness that runs a fixed set of tasks through agent CLIs against the gateway and grades the resulting state of the API.
See [`eval/README.md`](eval/README.md).

[`AGENTS.md`](AGENTS.md) describes the architecture, component by component.

## License and credits

MIT, see [`LICENSE`](LICENSE).

api-to-mcp is published by Tilia.coop. It is built on [API Platform](https://api-platform.com) and the MCP PHP SDK (`mcp/sdk`), and started as a
Hydra-only bridge: the paper about that first version is on [HAL](https://hal.science/hal-05630480v2), its source in [`paper/`](paper/).
