<?php

declare(strict_types=1);

namespace ApiToMcp\Auth;

use ApiToMcp\Security\AsymmetricSignatureAlgorithms;
use ApiToMcp\Security\ProtectedResource;

final readonly class GatewayAuthConfig
{
    public AuthMode $mode;
    public string $issuer;
    /** @var list<string> */
    public array $audiences;
    /** @var list<string> */
    public array $algorithms;
    /** @var array<string, mixed> */
    public array $requiredClaims;
    public UpstreamAuthMode $upstream;
    private ?ProtectedResource $resource;
    private ?TokenExchangeSettings $exchange;

    /**
     * @param array<string, string> $staticCredentials
     * @param list<?string>         $audiences
     * @param list<?string>         $algorithms
     * @param array<string, mixed>  $requiredClaims    claim name => the value an accepted token must carry
     */
    public function __construct(
        string $mode,
        #[\SensitiveParameter]
        array $staticCredentials,
        string $issuer,
        string $resource,
        array $audiences,
        array $algorithms,
        array $requiredClaims,
        string $upstreamAuth = '',
        string $clientId = '',
        #[\SensitiveParameter]
        string $clientSecret = '',
        string $upstreamAudience = '',
        string $upstreamResource = '',
        string $upstreamScope = '',
        string $tokenEndpoint = '',
        string $introspectionEndpoint = '',
    ) {
        $mode = trim($mode);
        $issuer = trim($issuer);
        $resource = trim($resource);
        $hasTable = [] !== $staticCredentials;

        $this->mode = match (true) {
            '' === $mode => $hasTable ? AuthMode::Static : AuthMode::None,
            default => AuthMode::tryFrom($mode) ?? throw new InvalidAuthConfiguration(\sprintf('api_to_mcp.auth.mode must be one of none, static, oauth; "%s" given.', $mode)),
        };

        $upstreamAuth = trim($upstreamAuth);
        $exchange = ['api_to_mcp.auth.upstream.exchange.client_id' => trim($clientId), 'api_to_mcp.auth.upstream.exchange.client_secret' => $clientSecret, 'api_to_mcp.auth.upstream.exchange.audience' => trim($upstreamAudience), 'api_to_mcp.auth.upstream.exchange.resource' => trim($upstreamResource), 'api_to_mcp.auth.upstream.exchange.scope' => trim($upstreamScope), 'api_to_mcp.auth.upstream.exchange.token_endpoint' => trim($tokenEndpoint), 'api_to_mcp.auth.upstream.exchange.introspection_endpoint' => trim($introspectionEndpoint)];

        if (!\in_array($upstreamAuth, ['', UpstreamAuthMode::None->value, UpstreamAuthMode::Exchange->value], true)) {
            throw new InvalidAuthConfiguration(\sprintf('api_to_mcp.auth.upstream.mode must be one of none, exchange; "%s" given.', $upstreamAuth));
        }
        if (AuthMode::OAuth !== $this->mode && UpstreamAuthMode::Exchange->value === $upstreamAuth) {
            throw new InvalidAuthConfiguration(\sprintf('api_to_mcp.auth.upstream.mode=exchange trades the token of an OAuth caller, and the gateway runs in "%s" mode: set api_to_mcp.auth.mode=oauth, or remove api_to_mcp.auth.upstream.mode.', $this->mode->value));
        }
        $unused = [];
        foreach ($exchange as $setting => $value) {
            if ('' !== $value) {
                $unused[] = $setting;
            }
        }

        if (UpstreamAuthMode::Exchange->value !== $upstreamAuth && [] !== $unused) {
            throw new InvalidAuthConfiguration(\sprintf('%s is set but no token exchange is configured and it would not be used: set api_to_mcp.auth.upstream.mode=exchange (with api_to_mcp.auth.mode=oauth), or remove it.', implode(', ', $unused)));
        }

        if (AuthMode::OAuth !== $this->mode) {
            if (AuthMode::Static === $this->mode && '' !== $upstreamAuth) {
                throw new InvalidAuthConfiguration('api_to_mcp.auth.upstream.mode=none contradicts the static token table, whose credentials are sent upstream: remove api_to_mcp.auth.upstream.mode, or empty api_to_mcp.auth.static_credentials.');
            }
            $this->upstream = AuthMode::Static === $this->mode ? UpstreamAuthMode::Static : UpstreamAuthMode::None;
            $this->exchange = null;

            if ('' !== $issuer || '' !== $resource) {
                throw new InvalidAuthConfiguration(\sprintf('api_to_mcp.auth.oauth.issuer or api_to_mcp.auth.oauth.resource is set but the gateway runs in "%s" mode and would not validate any token: set api_to_mcp.auth.mode=oauth, or remove them.', $this->mode->value));
            }
            if (AuthMode::Static === $this->mode && !$hasTable) {
                throw new InvalidAuthConfiguration('api_to_mcp.auth.mode=static needs the token table: set api_to_mcp.auth.static_credentials to a map of gateway token => upstream Authorization value.');
            }
            if (AuthMode::None === $this->mode && $hasTable) {
                throw new InvalidAuthConfiguration('api_to_mcp.auth.mode=none ignores the token table: set api_to_mcp.auth.mode=static (or leave it unset) to use api_to_mcp.auth.static_credentials, or empty api_to_mcp.auth.static_credentials.');
            }

            $this->issuer = '';
            $this->resource = null;
            $this->audiences = $this->algorithms = $this->requiredClaims = [];

            return;
        }

        if ($hasTable) {
            throw new InvalidAuthConfiguration('api_to_mcp.auth.mode=oauth does not use the static token table: empty api_to_mcp.auth.static_credentials, or set api_to_mcp.auth.mode=static.');
        }
        if ('' === $issuer) {
            throw new InvalidAuthConfiguration('api_to_mcp.auth.mode=oauth needs the authorization server: set api_to_mcp.auth.oauth.issuer to its issuer URL, e.g. https://idp.example.com/realms/demo.');
        }
        if ('' === $resource) {
            throw new InvalidAuthConfiguration('api_to_mcp.auth.mode=oauth needs the canonical URI of the MCP endpoint: set api_to_mcp.auth.oauth.resource, e.g. https://gateway.example.com/mcp.');
        }

        $parts = parse_url($issuer);
        if (false === $parts || !isset($parts['host']) || !\in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true) || isset($parts['query']) || isset($parts['fragment'])) {
            throw new InvalidAuthConfiguration(\sprintf('api_to_mcp.auth.oauth.issuer must be an absolute http(s) URL without a query or a fragment; "%s" given.', $issuer));
        }

        try {
            $this->resource = new ProtectedResource($resource);
        } catch (\InvalidArgumentException) {
            throw new InvalidAuthConfiguration(\sprintf('api_to_mcp.auth.oauth.resource must be an absolute http(s) URI without a fragment or a query; "%s" given.', $resource));
        }

        $algorithms = self::clean($algorithms);
        if ([] === $algorithms) {
            throw new InvalidAuthConfiguration('api_to_mcp.auth.mode=oauth needs at least one signature algorithm: set api_to_mcp.auth.oauth.jwt_algorithms, e.g. [RS256, ES256].');
        }
        if ([] !== $refused = array_diff($algorithms, AsymmetricSignatureAlgorithms::names())) {
            throw new InvalidAuthConfiguration(\sprintf('api_to_mcp.auth.oauth.jwt_algorithms only accepts asymmetric algorithms (%s); "%s" given.', implode(', ', AsymmetricSignatureAlgorithms::names()), implode(', ', $refused)));
        }

        $this->issuer = $issuer;
        $this->algorithms = $algorithms;
        $this->audiences = self::clean($audiences) ?: [$resource];
        $this->requiredClaims = $requiredClaims;

        if ('' === $upstreamAuth) {
            throw new InvalidAuthConfiguration('api_to_mcp.auth.mode=oauth needs api_to_mcp.auth.upstream.mode to say how the upstream API is called: "none" sends no credential upstream; "exchange" needs api_to_mcp.auth.upstream.exchange.client_id, api_to_mcp.auth.upstream.exchange.client_secret and api_to_mcp.auth.upstream.exchange.audience or api_to_mcp.auth.upstream.exchange.resource (RFC 8693 token exchange at api_to_mcp.auth.oauth.issuer).');
        }
        $this->upstream = UpstreamAuthMode::from($upstreamAuth);
        $this->exchange = UpstreamAuthMode::Exchange === $this->upstream ? self::exchangeSettings($exchange, $issuer) : null;
    }

    public function exchange(): TokenExchangeSettings
    {
        return $this->exchange ?? throw new \LogicException(\sprintf('There is no token exchange with api_to_mcp.auth.upstream.mode=%s.', $this->upstream->value));
    }

    /**
     * @param array<string, string> $values
     */
    private static function exchangeSettings(#[\SensitiveParameter] array $values, string $issuer): TokenExchangeSettings
    {
        foreach (['api_to_mcp.auth.upstream.exchange.client_id' => 'the client the gateway is at the authorization server', 'api_to_mcp.auth.upstream.exchange.client_secret' => 'the secret of that client'] as $name => $meaning) {
            if ('' === $values[$name]) {
                throw new InvalidAuthConfiguration(\sprintf('api_to_mcp.auth.upstream.mode=exchange needs %s: set %s.', $meaning, $name));
            }
        }
        if ('' === $values['api_to_mcp.auth.upstream.exchange.audience'] && '' === $values['api_to_mcp.auth.upstream.exchange.resource']) {
            throw new InvalidAuthConfiguration('api_to_mcp.auth.upstream.mode=exchange needs the target of the exchanged token: set api_to_mcp.auth.upstream.exchange.audience (the name the authorization server knows the upstream API by, e.g. its Keycloak client id) or api_to_mcp.auth.upstream.exchange.resource (its URI, RFC 8707).');
        }

        $resource = $values['api_to_mcp.auth.upstream.exchange.resource'];
        if ('' !== $resource && (!\is_string(parse_url($resource, \PHP_URL_SCHEME)) || str_contains($resource, '#'))) {
            throw new InvalidAuthConfiguration(\sprintf('api_to_mcp.auth.upstream.exchange.resource must be an absolute URI without a fragment; "%s" given.', $resource));
        }

        foreach (['api_to_mcp.auth.upstream.exchange.token_endpoint', 'api_to_mcp.auth.upstream.exchange.introspection_endpoint'] as $name) {
            if ('' === $endpoint = $values[$name]) {
                continue;
            }
            $scheme = strtolower((string) parse_url($endpoint, \PHP_URL_SCHEME));
            if (!\in_array($scheme, ['http', 'https'], true) || !\is_string(parse_url($endpoint, \PHP_URL_HOST)) || str_contains($endpoint, '#')) {
                throw new InvalidAuthConfiguration(\sprintf('%s must be an absolute http(s) URL without a fragment; "%s" given.', $name, $endpoint));
            }
            if ('https' !== $scheme && str_starts_with(strtolower($issuer), 'https://')) {
                throw new InvalidAuthConfiguration(\sprintf('%s must use the "https" scheme, as api_to_mcp.auth.oauth.issuer does: the client secret and the caller\'s token are sent to it.', $name));
            }
        }

        return new TokenExchangeSettings(
            $values['api_to_mcp.auth.upstream.exchange.client_id'],
            $values['api_to_mcp.auth.upstream.exchange.client_secret'],
            $values['api_to_mcp.auth.upstream.exchange.audience'] ?: null,
            $resource ?: null,
            implode(' ', preg_split('/\s+/', $values['api_to_mcp.auth.upstream.exchange.scope'], flags: \PREG_SPLIT_NO_EMPTY) ?: []) ?: null,
            $values['api_to_mcp.auth.upstream.exchange.token_endpoint'] ?: null,
            $values['api_to_mcp.auth.upstream.exchange.introspection_endpoint'] ?: null,
        );
    }

    public function resource(): ProtectedResource
    {
        return $this->resource ?? throw new \LogicException(\sprintf('There is no protected resource in "%s" mode.', $this->mode->value));
    }

    /**
     * @param list<?string> $values
     *
     * @return list<string>
     */
    private static function clean(array $values): array
    {
        $cleaned = [];
        $seen = [];
        foreach ($values as $value) {
            $value = trim($value ?? '');
            if ('' !== $value && !isset($seen[$value])) {
                $seen[$value] = true;
                $cleaned[] = $value;
            }
        }

        return $cleaned;
    }
}
