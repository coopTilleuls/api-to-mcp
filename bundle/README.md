# ApiToMcpBundle

A Symfony bundle that puts an MCP server in front of one HTTP API. It reads the API's own self-description (Hydra/JSON-LD, HAL-FORMS,
HAL, OpenAPI, JSON:API) and exposes it as two tools, `read_api_resource` and `invoke_api_operation`.

The [api-to-mcp repository](https://github.com/coopTilleuls/api-to-mcp) is where it is developed, and its application is the reference
use of this bundle: `config/packages/api_to_mcp.yaml`, `config/packages/security.yaml` and `config/routes.yaml` there are a working setup.

## Requirements

- PHP 8.4 or later, Symfony 7.4 or 8.
- FrameworkBundle, SecurityBundle, ApiPlatformBundle (API Platform 5.0) and McpBundle (`symfony/mcp-bundle` with `mcp/sdk` 0.10).

No tag of `symfony/mcp-bundle` requires `mcp/sdk ^0.10` yet, and API Platform 5.0 went back to `^0.9` in v5.0.13. Until both are
released, the application requires `symfony/mcp-bundle: dev-main` and `api-platform/core: 5.0.x-dev#71ba05f` (api-platform/core#8959), with `"minimum-stability": "dev"` and
`"prefer-stable": true`.

## Installation

```console
composer require tilia/api-to-mcp-bundle
```

The package is not published yet: it lives in `bundle/` of the api-to-mcp repository, whose root is the application. Until it is, declare
a `path` repository pointing to `bundle/` of a checkout and require it at `@dev`:

```console
composer config repositories.api-to-mcp '{"type": "path", "url": "../api-to-mcp/bundle"}'
composer require tilia/api-to-mcp-bundle:@dev
```

Register the bundle when Symfony Flex does not:

```php
// config/bundles.php
return [
    // ...
    ApiToMcp\ApiToMcpBundle::class => ['all' => true],
];
```

Import its routes and those of McpBundle:

```yaml
# config/routes.yaml
mcp:
    resource: .
    type: mcp

api_to_mcp:
    resource: '@ApiToMcpBundle/config/routes.php'
```

## Configuration

Only the API is required:

```yaml
# config/packages/api_to_mcp.yaml
api_to_mcp:
    upstream:
        base_url: '%env(UPSTREAM_BASE_URL)%'
```

Every setting, with its default:

```yaml
api_to_mcp:
    upstream:
        base_url: ~                     # required: requests to any other scheme, host or port are refused
        accept: ''                      # Accept header; empty negotiates, e.g. application/ld+json pins Hydra
        openapi_document_url: ''        # OpenAPI document when the answers link none
        tls_verify: true
    mcp:
        path: /mcp
        legacy_discovery_mode: static   # clients older than MCP 2026-07-28: static, dynamic, groups or flat
        allowed_hosts: []               # Host names accepted besides localhost, 127.0.0.1 and [::1]
        cors_allow_origins: []          # exact origins, or ['*']
        instructions: {}                # static, dynamic, groups: defaults in config/instructions/
        session:
            directory: '%kernel.cache_dir%/mcp/api_to_mcp'
            ttl: 3600
    auth:
        mode: ''                        # none, static or oauth; empty: static when static_credentials is set, none otherwise
        static_credentials: {}          # gateway bearer token => upstream Authorization value
        oauth:
            issuer: ''
            resource: ''                # URL of the MCP endpoint as clients reach it
            audiences: []               # empty: resource
            jwt_algorithms: [RS256, ES256]
            required_claims: {}
        upstream:
            mode: ''                    # oauth mode, required: none, or exchange (RFC 8693)
            exchange: { client_id: '', client_secret: '', audience: '', resource: '', scope: '', token_endpoint: '', introspection_endpoint: '' }
```

Settings are read when a service is first built, so environment placeholders stay runtime values. A list or a map takes an array
variable: `allowed_hosts: '%env(csv:MCP_ALLOWED_HOSTS)%'`, `static_credentials: '%env(json:UPSTREAM_CREDENTIALS)%'`. A contradictory
`auth` combination, an invalid `upstream.base_url` or a malformed `allowed_hosts` entry stops the boot with a message naming the setting.
The `upstream.base_url` check is skipped on the CLI, so `cache:clear` runs in an image build where no variable is set.

### What the bundle configures

- The MCP server `api_to_mcp` of McpBundle: HTTP on `mcp.path`, stdio, a file session store, the instructions. Run it over stdio with
  `bin/console mcp:server api_to_mcp`. Other options of `mcp.servers.api_to_mcp` (e.g. `session.lock`, `cache`) can be set in
  the application's `mcp` configuration, except the HTTP path: a path other than `api_to_mcp.mcp.path` fails the container compilation,
  since the oauth firewall, the CORS policy and the gateway token check match `api_to_mcp.mcp.path`. The Host and Origin checks of
  its transport always come from `mcp.allowed_hosts`, `auth.oauth.resource` and `mcp.cors_allow_origins`.
- The scoped HTTP client `api_to_mcp.upstream_client`, which only reaches `upstream.base_url`.
- The OAuth protected resource metadata (RFC 9728) under `/.well-known/oauth-protected-resource`, answered in oauth mode only.

### OAuth mode

With `auth.mode: oauth` the endpoint is an OAuth 2.1 resource server. The firewall is application configuration:

```yaml
# config/packages/security.yaml
security:
    firewalls:
        # The metadata stays public: a client without a token reads it to find the authorization server.
        oauth_metadata:
            pattern: ^/\.well-known/oauth-protected-resource
            security: false

        # Matches the MCP endpoint in oauth mode only, so the firewall can stay compiled in every mode.
        api_to_mcp:
            request_matcher: ApiToMcp\Auth\OAuthProtectedEndpoint
            stateless: true
            entry_point: ApiToMcp\Security\ProtectedResourceChallenge
            access_denied_handler: ApiToMcp\Security\ProtectedResourceChallenge
            access_token:
                token_handler: api_to_mcp.oauth.token_handler
                failure_handler: ApiToMcp\Security\ProtectedResourceChallenge

    access_control:
        # Without it a request without a token goes through as anonymous.
        - { request_matcher: ApiToMcp\Auth\OAuthProtectedEndpoint, roles: IS_AUTHENTICATED_FULLY }
```

The firewalls must come before any other firewall matching the MCP path. Setup against Keycloak and the error cases are described in
[`docs/oauth.md`](https://github.com/coopTilleuls/api-to-mcp/blob/main/docs/oauth.md).

## Limits

- One API per application.
- The tools are API Platform resources, which API Platform loads into every MCP server of the application, and McpBundle refuses a
  registry pattern that matches no service: the `api_to_mcp` server's registry is `"*"`. An application exposing its own MCP elements
  serves them on this server too.

## License

MIT, see [`LICENSE`](LICENSE).
