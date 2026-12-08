<?php

declare(strict_types=1);

namespace ApiToMcp;

use ApiToMcp\Auth\GatewayAuthConfig;
use ApiToMcp\Auth\OAuthProtectedEndpoint;
use ApiToMcp\DependencyInjection\McpServerPass;
use ApiToMcp\Http\CorsPolicy;
use ApiToMcp\Http\GatewayTokenListener;
use ApiToMcp\Http\SameOriginHttpClient;
use ApiToMcp\Http\UpstreamCredentials;
use ApiToMcp\JsonLd\Expander;
use ApiToMcp\Mcp\AllowedHosts;
use ApiToMcp\Mcp\DiscoveryMode;
use ApiToMcp\Mcp\DiscoveryModeResolver;
use ApiToMcp\Mcp\DynamicModeInstructions;
use ApiToMcp\Mcp\Format\OpenApi\OpenApiDocuments;
use ApiToMcp\Mcp\Format\UpstreamAccept;
use Symfony\Component\Config\Definition\Builder\NodeBuilder;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

use function Symfony\Component\DependencyInjection\Loader\Configurator\inline_service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

class ApiToMcpBundle extends AbstractBundle
{
    public const string SERVER = 'api_to_mcp';
    public const string UPSTREAM_CLIENT = 'api_to_mcp.upstream_client';
    private const string DEFAULT_PATH = '/mcp';
    private const string DEFAULT_SESSION_DIRECTORY = '%kernel.cache_dir%/mcp/api_to_mcp';
    private const int DEFAULT_SESSION_TTL = 3600;

    protected string $extensionAlias = 'api_to_mcp';

    public function getPath(): string
    {
        return \dirname(__DIR__);
    }

    public function build(ContainerBuilder $container): void
    {
        $container->addCompilerPass(new McpServerPass());
    }

    public function configure(DefinitionConfigurator $definition): void
    {
        $root = $definition->rootNode()->children();

        $upstream = $root->arrayNode('upstream')->isRequired()->children();
        $upstream
            ->stringNode('base_url')
            ->info('Base URL of the one API the gateway serves. Requests to any other scheme, host or port are refused.')
            ->isRequired()
            ->end()
            ->stringNode('accept')
            ->info('Accept header of every upstream request that names none. Empty: every media type the formats read, so the Content-Type of the answer selects the format.')
            ->defaultValue('')
            ->end()
            ->stringNode('openapi_document_url')
            ->info('OpenAPI document used when a JSON answer has no Link rel="service-desc", and to describe an upstream root that answers nothing usable.')
            ->defaultValue('')
            ->end()
            ->booleanNode('tls_verify')
            ->info('Verify the certificate and host name of the upstream API. false only for a local API with a self-signed certificate.')
            ->defaultTrue()
            ->end()
        ;

        $mcp = $root->arrayNode('mcp')->addDefaultsIfNotSet()->children();
        $mcp
            ->stringNode('path')
            ->info('Path of the MCP endpoint, also the one the oauth firewall protects.')
            ->defaultValue(self::DEFAULT_PATH)
            ->end()
            ->stringNode('legacy_discovery_mode')
            ->info('What clients older than MCP 2026-07-28 get: static, dynamic, groups or flat. Newer clients always get static.')
            ->defaultValue(DiscoveryMode::Static->value)
            ->validate()
            // An environment placeholder is validated with an empty string: its value is checked at boot.
            ->ifTrue(static fn (string $mode): bool => '' !== $mode && null === DiscoveryMode::tryFrom($mode))
            ->thenInvalid(\sprintf('Expected one of %s, got %%s.', implode(', ', DiscoveryMode::values())))
            ->end()
            ->end()
        ;
        self::arrayNode($mcp, 'allowed_hosts', 'Host names, without scheme or port, the MCP endpoint may be reached under besides localhost, 127.0.0.1 and [::1]. In oauth mode the host of auth.oauth.resource is added.');
        self::arrayNode($mcp, 'cors_allow_origins', 'Exact origins (scheme, host, port) a browser-based MCP client may call the endpoint from, or "*" for any. Empty: no CORS answer.');
        $mcp
            ->arrayNode('instructions')
            ->addDefaultsIfNotSet()
            ->children()
            ->stringNode('static')->info('Server instructions of the static mode, the one server/discover always serves.')->defaultValue($this->defaultInstructions('static'))->end()
            ->stringNode('dynamic')->info('Sent on a dynamic-mode initialize instead of the static ones.')->defaultValue($this->defaultInstructions('dynamic'))->end()
            ->stringNode('groups')->info('Sent on initialize to a client declaring io.modelcontextprotocol/groups.')->defaultValue($this->defaultInstructions('groups'))->end()
            ->end()
            ->end()
            ->arrayNode('session')
            ->info('File store of the MCP sessions, which the dynamic and groups modes keep their discovered tools in.')
            ->addDefaultsIfNotSet()
            ->children()
            ->stringNode('directory')->defaultValue(self::DEFAULT_SESSION_DIRECTORY)->end()
            ->integerNode('ttl')->info('Seconds a session lives without a request.')->min(1)->defaultValue(self::DEFAULT_SESSION_TTL)->end()
            ->end()
            ->end()
        ;

        $auth = $root->arrayNode('auth')->addDefaultsIfNotSet()->children();
        $auth
            ->stringNode('mode')
            ->info('How MCP clients authenticate: none, static (the static_credentials table) or oauth (an OAuth 2.1 resource server). Empty: static when static_credentials holds something, none otherwise.')
            ->defaultValue('')
            ->end()
        ;
        self::arrayNode($auth, 'static_credentials', 'Gateway bearer token => upstream Authorization header value, e.g. {"gw-admin": "Bearer upstream-admin"}. Empty: no credential is ever sent upstream.');

        $oauth = $auth->arrayNode('oauth')->addDefaultsIfNotSet()->children();
        $oauth
            ->stringNode('issuer')
            ->info('Issuer URL of the authorization server: its OpenID discovery document (or RFC 8414 metadata) names the keys and the token endpoint.')
            ->defaultValue('')
            ->end()
            ->stringNode('resource')
            ->info('Canonical URI of the MCP endpoint as clients reach it, served as is in the protected resource metadata.')
            ->defaultValue('')
            ->end()
        ;
        self::arrayNode($oauth, 'audiences', 'Accepted values of the token "aud" claim. Empty: resource.');
        self::arrayNode($oauth, 'jwt_algorithms', 'Accepted JWS algorithms, asymmetric only.', ['RS256', 'ES256']);
        self::arrayNode($oauth, 'required_claims', 'Claim => value every accepted token must carry.');

        $upstreamAuth = $auth->arrayNode('upstream')->addDefaultsIfNotSet()->children();
        $upstreamAuth
            ->stringNode('mode')
            ->info('oauth mode, required. How the upstream API is called for an OAuth caller: none, or exchange (RFC 8693). The caller\'s own token is never sent upstream.')
            ->defaultValue('')
            ->end()
            ->arrayNode('exchange')
            ->addDefaultsIfNotSet()
            ->children()
            ->stringNode('client_id')->info('The client the gateway authenticates as at the token endpoint.')->defaultValue('')->end()
            ->stringNode('client_secret')->info('Secret of that client, sent as HTTP Basic to the token endpoint only.')->defaultValue('')->end()
            ->stringNode('audience')->info('Who the exchanged token is for, as the authorization server names the upstream API ("audience" parameter).')->defaultValue('')->end()
            ->stringNode('resource')->info('URI of the upstream API ("resource" parameter, RFC 8707). One of audience and resource is required.')->defaultValue('')->end()
            ->stringNode('scope')->info('Scopes asked for the exchanged token, space separated. Empty: the authorization server decides.')->defaultValue('')->end()
            ->stringNode('token_endpoint')->info('Empty: the "token_endpoint" of the discovery document of the issuer.')->defaultValue('')->end()
            ->stringNode('introspection_endpoint')->info('Asked whether the caller\'s token is still active when the exchange is refused with "invalid_request". Empty: the "introspection_endpoint" of the discovery document.')->defaultValue('')->end()
            ->end()
            ->end()
        ;
    }

    /**
     * The scoped upstream client and the MCP server options are framework and mcp configuration: they are prepended from the raw
     * api_to_mcp configuration, whose environment placeholders are not resolvable yet.
     */
    public function prependExtension(ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $configs = $builder->getExtensionConfig($this->extensionAlias);

        if (null !== $baseUrl = self::rawSetting($configs, ['upstream', 'base_url'])) {
            $verify = self::rawSetting($configs, ['upstream', 'tls_verify']) ?? true;
            $builder->prependExtensionConfig('framework', ['http_client' => ['scoped_clients' => [self::UPSTREAM_CLIENT => [
                'base_uri' => $baseUrl,
                'verify_peer' => $verify,
                'verify_host' => $verify,
                // SameOriginHttpClient follows redirects itself, checking each Location.
                'max_redirects' => 0,
            ]]]]);
        }

        // The gateway's tools are API Platform resources, which API Platform loads into every server, and dynamic tools registered at
        // runtime: none is a tagged service, and McpBundle refuses a registry pattern that matches no service, so only "*" is accepted.
        $builder->prependExtensionConfig('mcp', ['servers' => [self::SERVER => [
            'instructions' => self::rawSetting($configs, ['mcp', 'instructions', 'static']) ?? $this->defaultInstructions('static'),
            'transports' => ['http' => true, 'stdio' => true],
            'http' => ['path' => self::rawSetting($configs, ['mcp', 'path']) ?? self::DEFAULT_PATH],
            'session' => [
                'store' => 'file',
                'directory' => self::rawSetting($configs, ['mcp', 'session', 'directory']) ?? self::DEFAULT_SESSION_DIRECTORY,
                'ttl' => self::rawSetting($configs, ['mcp', 'session', 'ttl']) ?? self::DEFAULT_SESSION_TTL,
            ],
            'registry' => ['tools' => ['*']],
        ]]]);
    }

    /**
     * @param array<string, mixed> $config
     */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $container->import($this->getPath() . '/config/services.php');

        $services = $container->services();
        $upstream = $config['upstream'];
        $mcp = $config['mcp'];
        $auth = $config['auth'];
        $exchange = $auth['upstream']['exchange'];

        $authArguments = [
            '$mode' => $auth['mode'],
            '$staticCredentials' => $auth['static_credentials'],
            '$issuer' => $auth['oauth']['issuer'],
            '$resource' => $auth['oauth']['resource'],
            '$audiences' => $auth['oauth']['audiences'],
            '$algorithms' => $auth['oauth']['jwt_algorithms'],
            '$requiredClaims' => $auth['oauth']['required_claims'],
            '$upstreamAuth' => $auth['upstream']['mode'],
            '$clientId' => $exchange['client_id'],
            '$clientSecret' => $exchange['client_secret'],
            '$upstreamAudience' => $exchange['audience'],
            '$upstreamResource' => $exchange['resource'],
            '$upstreamScope' => $exchange['scope'],
            '$tokenEndpoint' => $exchange['token_endpoint'],
            '$introspectionEndpoint' => $exchange['introspection_endpoint'],
        ];
        foreach ([GatewayAuthConfig::class, 'api_to_mcp.boot_check.auth_config'] as $id) {
            $services->get($id)->args($authArguments);
        }
        foreach ([AllowedHosts::class, 'api_to_mcp.boot_check.allowed_hosts'] as $id) {
            $services->get($id)->arg('$allowed', $mcp['allowed_hosts']);
        }

        $services->get(UpstreamCredentials::class)->arg('$credentials', $auth['static_credentials']);
        $services->get('api_to_mcp.boot_check.upstream_base_url')->arg('$url', $upstream['base_url']);
        $services->get('api_to_mcp.boot_check.legacy_discovery_mode')->args([$mcp['legacy_discovery_mode']]);
        $services->get(SameOriginHttpClient::class)->arg('$baseUri', $upstream['base_url']);
        $services->get(Expander::class)->arg('$baseUrl', $upstream['base_url']);
        $services->get(UpstreamAccept::class)->arg('$configured', $upstream['accept']);
        $services->get(OpenApiDocuments::class)->arg('$configuredUrl', $upstream['openapi_document_url']);

        $services->get(DiscoveryModeResolver::class)->arg('$legacyMode', inline_service(DiscoveryMode::class)->factory([DiscoveryMode::class, 'fromSetting'])->args([$mcp['legacy_discovery_mode']]));
        $services->get(DynamicModeInstructions::class)
            ->arg('$instructions', $mcp['instructions']['dynamic'])
            ->arg('$groupsInstructions', $mcp['instructions']['groups'])
        ;
        $services->get(CorsPolicy::class)
            ->arg('$allowOrigins', $mcp['cors_allow_origins'])
            ->arg('$path', $mcp['path'])
        ;
        $services->get(OAuthProtectedEndpoint::class)->arg('$path', $mcp['path']);
        $services->get(GatewayTokenListener::class)->arg('$path', $mcp['path']);
        $builder->setParameter(McpServerPass::PATH_PARAMETER, $mcp['path']);
        $services->get('api_to_mcp.boot_check.allowed_hosts')->arg('$auth', service('api_to_mcp.boot_check.auth_config'));
    }

    /**
     * A wrong combination of settings stops the boot instead of the first request that reads it.
     */
    public function boot(): void
    {
        if (!$this->container instanceof Container) {
            return;
        }

        if ($this->checksUpstreamAtBoot()) {
            $this->container->get('api_to_mcp.boot_check.upstream_base_url');
        }
        $this->container->get('api_to_mcp.boot_check.auth_config');
        $this->container->get('api_to_mcp.boot_check.allowed_hosts');
        $this->container->get('api_to_mcp.boot_check.legacy_discovery_mode');
        // The check must not freeze the variables it read: services resolve them when they are first built.
        $this->container->resetEnvCache();
    }

    // The CLI is exempt: a production image runs cache:clear, which boots the kernel, before any variable is set.
    protected function checksUpstreamAtBoot(): bool
    {
        return \PHP_SAPI !== 'cli';
    }

    private function defaultInstructions(string $mode): string
    {
        $file = $this->getPath() . "/config/instructions/{$mode}.txt";

        if (!is_file($file)) {
            throw new \LogicException(\sprintf('The default instructions "%s" are missing.', $file));
        }

        return (string) file_get_contents($file);
    }

    /**
     * A list or a map that an array environment variable (csv:, json:) may provide: an array node refuses placeholders.
     *
     * @param list<string> $default
     */
    private static function arrayNode(NodeBuilder $children, string $name, string $info, array $default = []): void
    {
        $children
            ->variableNode($name)
            ->info($info)
            ->defaultValue($default)
            ->validate()
            ->ifTrue(static fn (mixed $value): bool => !\is_array($value))
            ->thenInvalid('Expected an array, or an array environment variable such as %%env(csv:NAME)%% or %%env(json:NAME)%%, got %s.')
            ->end()
            ->end()
        ;
    }

    /**
     * @param list<array<string, mixed>> $configs
     * @param list<string>               $path
     */
    private static function rawSetting(array $configs, array $path): mixed
    {
        $value = null;
        foreach ($configs as $config) {
            foreach ($path as $key) {
                if (!\is_array($config) || !\array_key_exists($key, $config)) {
                    continue 2;
                }
                $config = $config[$key];
            }
            $value = $config;
        }

        return $value;
    }
}
