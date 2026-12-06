<?php

declare(strict_types=1);

namespace App\Auth;

use App\Security\AsymmetricSignatureAlgorithms;
use App\Security\ProtectedResource;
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
    private ?ProtectedResource $resource;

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
    ) {
        $mode = trim($mode);
        $issuer = trim($issuer);
        $resource = trim($resource);
        $hasTable = [] !== $staticCredentials;

        $this->mode = match (true) {
            '' === $mode => $hasTable ? AuthMode::Static : AuthMode::None,
            default => AuthMode::tryFrom($mode) ?? throw new InvalidAuthConfiguration(\sprintf('GATEWAY_AUTH must be one of none, static, oauth; "%s" given.', $mode)),
        };

        if (AuthMode::OAuth !== $this->mode) {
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
