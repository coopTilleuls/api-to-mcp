<?php

declare(strict_types=1);

namespace ApiToMcp\Auth;

use ApiToMcp\Security\AsymmetricSignatureAlgorithms;
use ApiToMcp\Security\ProtectedResource;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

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
        #[Autowire(env: 'GATEWAY_AUTH')]
        string $mode,
        #[\SensitiveParameter]
        #[Autowire(env: 'json:UPSTREAM_CREDENTIALS')]
        array $staticCredentials,
        #[Autowire(env: 'OAUTH_ISSUER')]
        string $issuer,
        #[Autowire(env: 'OAUTH_RESOURCE')]
        string $resource,
        #[Autowire(env: 'csv:OAUTH_AUDIENCE')]
        array $audiences,
        #[Autowire(env: 'csv:OAUTH_JWT_ALGORITHMS')]
        array $algorithms,
        #[Autowire(env: 'json:OAUTH_REQUIRED_CLAIMS')]
        array $requiredClaims,
        #[Autowire(env: 'UPSTREAM_AUTH')]
        string $upstreamAuth = '',
        #[Autowire(env: 'OAUTH_CLIENT_ID')]
        string $clientId = '',
        #[\SensitiveParameter]
        #[Autowire(env: 'OAUTH_CLIENT_SECRET')]
        string $clientSecret = '',
        #[Autowire(env: 'UPSTREAM_AUDIENCE')]
        string $upstreamAudience = '',
        #[Autowire(env: 'UPSTREAM_RESOURCE')]
        string $upstreamResource = '',
        #[Autowire(env: 'UPSTREAM_SCOPE')]
        string $upstreamScope = '',
        #[Autowire(env: 'OAUTH_TOKEN_ENDPOINT')]
        string $tokenEndpoint = '',
        #[Autowire(env: 'OAUTH_INTROSPECTION_ENDPOINT')]
        string $introspectionEndpoint = '',
    ) {
        $mode = trim($mode);
        $issuer = trim($issuer);
        $resource = trim($resource);
        $hasTable = [] !== $staticCredentials;

        $this->mode = match (true) {
            '' === $mode => $hasTable ? AuthMode::Static : AuthMode::None,
            default => AuthMode::tryFrom($mode) ?? throw new InvalidAuthConfiguration(\sprintf('GATEWAY_AUTH must be one of none, static, oauth; "%s" given.', $mode)),
        };

        $upstreamAuth = trim($upstreamAuth);
        $exchange = ['OAUTH_CLIENT_ID' => trim($clientId), 'OAUTH_CLIENT_SECRET' => $clientSecret, 'UPSTREAM_AUDIENCE' => trim($upstreamAudience), 'UPSTREAM_RESOURCE' => trim($upstreamResource), 'UPSTREAM_SCOPE' => trim($upstreamScope), 'OAUTH_TOKEN_ENDPOINT' => trim($tokenEndpoint), 'OAUTH_INTROSPECTION_ENDPOINT' => trim($introspectionEndpoint)];

        if (!\in_array($upstreamAuth, ['', UpstreamAuthMode::None->value, UpstreamAuthMode::Exchange->value], true)) {
            throw new InvalidAuthConfiguration(\sprintf('UPSTREAM_AUTH must be one of none, exchange; "%s" given.', $upstreamAuth));
        }
        if (AuthMode::OAuth !== $this->mode && UpstreamAuthMode::Exchange->value === $upstreamAuth) {
            throw new InvalidAuthConfiguration(\sprintf('UPSTREAM_AUTH=exchange trades the token of an OAuth caller, and the gateway runs in "%s" mode: set GATEWAY_AUTH=oauth, or remove UPSTREAM_AUTH.', $this->mode->value));
        }
        if (UpstreamAuthMode::Exchange->value !== $upstreamAuth && [] !== $unused = array_keys(array_filter($exchange, static fn (string $value): bool => '' !== $value))) {
            throw new InvalidAuthConfiguration(\sprintf('%s is set but no token exchange is configured and it would not be used: set UPSTREAM_AUTH=exchange (with GATEWAY_AUTH=oauth), or remove it.', implode(', ', $unused)));
        }

        if (AuthMode::OAuth !== $this->mode) {
            if (AuthMode::Static === $this->mode && '' !== $upstreamAuth) {
                throw new InvalidAuthConfiguration('UPSTREAM_AUTH=none contradicts the static token table, whose credentials are sent upstream: remove UPSTREAM_AUTH, or empty UPSTREAM_CREDENTIALS.');
            }
            $this->upstream = AuthMode::Static === $this->mode ? UpstreamAuthMode::Static : UpstreamAuthMode::None;
            $this->exchange = null;

            if ('' !== $issuer || '' !== $resource) {
                throw new InvalidAuthConfiguration(\sprintf('OAUTH_ISSUER or OAUTH_RESOURCE is set but the gateway runs in "%s" mode and would not validate any token: set GATEWAY_AUTH=oauth, or remove them.', $this->mode->value));
            }
            if (AuthMode::Static === $this->mode && !$hasTable) {
                throw new InvalidAuthConfiguration('GATEWAY_AUTH=static needs the token table: set UPSTREAM_CREDENTIALS to a JSON map of gateway token => upstream Authorization value.');
            }
            if (AuthMode::None === $this->mode && $hasTable) {
                throw new InvalidAuthConfiguration('GATEWAY_AUTH=none ignores the token table: set GATEWAY_AUTH=static (or leave it unset) to use UPSTREAM_CREDENTIALS, or empty UPSTREAM_CREDENTIALS.');
            }

            $this->issuer = '';
            $this->resource = null;
            $this->audiences = $this->algorithms = $this->requiredClaims = [];

            return;
        }

        if ($hasTable) {
            throw new InvalidAuthConfiguration('GATEWAY_AUTH=oauth does not use the static token table: empty UPSTREAM_CREDENTIALS, or set GATEWAY_AUTH=static.');
        }
        if ('' === $issuer) {
            throw new InvalidAuthConfiguration('GATEWAY_AUTH=oauth needs the authorization server: set OAUTH_ISSUER to its issuer URL, e.g. https://idp.example.com/realms/demo.');
        }
        if ('' === $resource) {
            throw new InvalidAuthConfiguration('GATEWAY_AUTH=oauth needs the canonical URI of the MCP endpoint: set OAUTH_RESOURCE, e.g. https://gateway.example.com/mcp.');
        }

        $parts = parse_url($issuer);
        if (false === $parts || !isset($parts['host']) || !\in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true) || isset($parts['query']) || isset($parts['fragment'])) {
            throw new InvalidAuthConfiguration(\sprintf('OAUTH_ISSUER must be an absolute http(s) URL without a query or a fragment; "%s" given.', $issuer));
        }

        try {
            $this->resource = new ProtectedResource($resource);
        } catch (\InvalidArgumentException) {
            throw new InvalidAuthConfiguration(\sprintf('OAUTH_RESOURCE must be an absolute http(s) URI without a fragment or a query; "%s" given.', $resource));
        }

        $algorithms = self::clean($algorithms);
        if ([] === $algorithms) {
            throw new InvalidAuthConfiguration('GATEWAY_AUTH=oauth needs at least one signature algorithm: set OAUTH_JWT_ALGORITHMS, e.g. RS256,ES256.');
        }
        if ([] !== $refused = array_diff($algorithms, AsymmetricSignatureAlgorithms::names())) {
            throw new InvalidAuthConfiguration(\sprintf('OAUTH_JWT_ALGORITHMS only accepts asymmetric algorithms (%s); "%s" given.', implode(', ', AsymmetricSignatureAlgorithms::names()), implode(', ', $refused)));
        }

        $this->issuer = $issuer;
        $this->algorithms = $algorithms;
        $this->audiences = self::clean($audiences) ?: [$resource];
        $this->requiredClaims = $requiredClaims;

        if ('' === $upstreamAuth) {
            throw new InvalidAuthConfiguration('GATEWAY_AUTH=oauth needs UPSTREAM_AUTH to say how the upstream API is called: "none" sends no credential upstream; "exchange" needs OAUTH_CLIENT_ID, OAUTH_CLIENT_SECRET and UPSTREAM_AUDIENCE or UPSTREAM_RESOURCE (RFC 8693 token exchange at OAUTH_ISSUER).');
        }
        $this->upstream = UpstreamAuthMode::from($upstreamAuth);
        $this->exchange = UpstreamAuthMode::Exchange === $this->upstream ? self::exchangeSettings($exchange, $issuer) : null;
    }

    public function exchange(): TokenExchangeSettings
    {
        return $this->exchange ?? throw new \LogicException(\sprintf('There is no token exchange with UPSTREAM_AUTH=%s.', $this->upstream->value));
    }

    /**
     * @param array<string, string> $values
     */
    private static function exchangeSettings(#[\SensitiveParameter] array $values, string $issuer): TokenExchangeSettings
    {
        foreach (['OAUTH_CLIENT_ID' => 'the client the gateway is at the authorization server', 'OAUTH_CLIENT_SECRET' => 'the secret of that client'] as $name => $meaning) {
            if ('' === $values[$name]) {
                throw new InvalidAuthConfiguration(\sprintf('UPSTREAM_AUTH=exchange needs %s: set %s.', $meaning, $name));
            }
        }
        if ('' === $values['UPSTREAM_AUDIENCE'] && '' === $values['UPSTREAM_RESOURCE']) {
            throw new InvalidAuthConfiguration('UPSTREAM_AUTH=exchange needs the target of the exchanged token: set UPSTREAM_AUDIENCE (the name the authorization server knows the upstream API by, e.g. its Keycloak client id) or UPSTREAM_RESOURCE (its URI, RFC 8707).');
        }

        $resource = $values['UPSTREAM_RESOURCE'];
        if ('' !== $resource && (!\is_string(parse_url($resource, \PHP_URL_SCHEME)) || str_contains($resource, '#'))) {
            throw new InvalidAuthConfiguration(\sprintf('UPSTREAM_RESOURCE must be an absolute URI without a fragment; "%s" given.', $resource));
        }

        foreach (['OAUTH_TOKEN_ENDPOINT', 'OAUTH_INTROSPECTION_ENDPOINT'] as $name) {
            if ('' === $endpoint = $values[$name]) {
                continue;
            }
            $scheme = strtolower((string) parse_url($endpoint, \PHP_URL_SCHEME));
            if (!\in_array($scheme, ['http', 'https'], true) || !\is_string(parse_url($endpoint, \PHP_URL_HOST)) || str_contains($endpoint, '#')) {
                throw new InvalidAuthConfiguration(\sprintf('%s must be an absolute http(s) URL without a fragment; "%s" given.', $name, $endpoint));
            }
            if ('https' !== $scheme && str_starts_with(strtolower($issuer), 'https://')) {
                throw new InvalidAuthConfiguration(\sprintf('%s must use the "https" scheme, as OAUTH_ISSUER does: the client secret and the caller\'s token are sent to it.', $name));
            }
        }

        return new TokenExchangeSettings(
            $values['OAUTH_CLIENT_ID'],
            $values['OAUTH_CLIENT_SECRET'],
            $values['UPSTREAM_AUDIENCE'] ?: null,
            $resource ?: null,
            implode(' ', preg_split('/\s+/', $values['UPSTREAM_SCOPE'], flags: \PREG_SPLIT_NO_EMPTY) ?: []) ?: null,
            $values['OAUTH_TOKEN_ENDPOINT'] ?: null,
            $values['OAUTH_INTROSPECTION_ENDPOINT'] ?: null,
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
        return array_values(array_unique(array_filter(array_map(static fn (?string $value): string => trim($value ?? ''), $values), static fn (string $value): bool => '' !== $value)));
    }
}
