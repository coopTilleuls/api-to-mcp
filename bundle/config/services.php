<?php

declare(strict_types=1);

use ApiToMcp\Auth\GatewayAuthConfig;
use ApiToMcp\Auth\ModeUpstreamAuthorization;
use ApiToMcp\Auth\OAuthTokenHandlerFactory;
use ApiToMcp\Auth\UpstreamTokenExchangeFactory;
use ApiToMcp\Configuration\UpstreamBaseUrl;
use ApiToMcp\Controller\ProtectedResourceMetadataController;
use ApiToMcp\Http\CallerCredentialHttpClient;
use ApiToMcp\Http\NegotiatingHttpClient;
use ApiToMcp\Http\SameOriginHttpClient;
use ApiToMcp\Http\UpstreamAuthorization;
use ApiToMcp\JsonLd\Expander;
use ApiToMcp\JsonLd\HttpClientDocumentLoader;
use ApiToMcp\Mcp\AffordanceStore;
use ApiToMcp\Mcp\AllowedHosts;
use ApiToMcp\Mcp\DiscoveryMode;
use ApiToMcp\Mcp\DynamicToolRegistry;
use ApiToMcp\Mcp\Groups\GroupToolRequestHandler;
use ApiToMcp\Mcp\Handler\DynamicToolRequestHandler;
use ApiToMcp\Mcp\RestoringRegistryDecorator;
use ApiToMcp\Security\CachedTokenExchange;
use ApiToMcp\Security\ProtectedResource;
use ApiToMcp\Security\TokenIntrospectionClient;
use ApiToMcp\State\ReadApiResourceProcessor;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\Security\Http\AccessToken\AccessTokenHandlerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

return static function (ContainerConfigurator $container): void {
    $services = $container->services()
        ->defaults()
        ->autowire()
        ->autoconfigure()
    ;

    $services->load('ApiToMcp\\', '../src/')
        ->exclude([
            '../src/ApiToMcpBundle.php',
            '../src/ApiResource/',
            '../src/Controller/',
            '../src/DependencyInjection/',
            '../src/Mcp/RestoringRegistryDecorator.php',
        ])
    ;

    // Routes are imported from config/routes.php: autoconfiguring #[Route] would also add them to the routing.controllers of the application.
    $services->set(ProtectedResourceMetadataController::class)
        ->autoconfigure(false)
        ->tag('controller.service_arguments')
    ;

    // Decorates mcp.server.api_to_mcp.registry before the TraceableRegistry in debug mode, to lazily restore dynamic tools from the session.
    $services->set(RestoringRegistryDecorator::class)
        ->decorate('mcp.server.api_to_mcp.registry', priority: 10)
        ->arg('$inner', service('.inner'))
    ;

    $services->set(DynamicToolRegistry::class)
        ->arg('$registry', service(RestoringRegistryDecorator::class . '.inner'))
    ;

    $services->set(GroupToolRequestHandler::class)
        ->arg('$registry', service('mcp.server.api_to_mcp.registry'))
    ;

    $services->set(AffordanceStore::class)
        ->arg('$sessionStore', service('mcp.server.api_to_mcp.session.store'))
    ;

    $services->set(DynamicToolRequestHandler::class)
        ->arg('$logger', service('logger'))
    ;

    $services->set(ReadApiResourceProcessor::class)
        ->arg('$upstreamClient', service('api_to_mcp.upstream_client'))
    ;

    $services->get(GatewayAuthConfig::class)->public();

    $services->alias(UpstreamAuthorization::class, ModeUpstreamAuthorization::class);

    // Discovery document and keys of the authorization server, and its token and introspection endpoints for the exchange. Never api_to_mcp.upstream_client: the identity provider may share the upstream's
    // origin and must not receive its credentials. Bounded, so a slow identity provider costs a 401 and not a stuck worker.
    $services->set('api_to_mcp.identity_provider.client', HttpClientInterface::class)
        ->factory([service('http_client'), 'withOptions'])
        ->args([['timeout' => 5, 'max_duration' => 10, 'max_redirects' => 0, 'verify_peer' => true, 'verify_host' => true]])
    ;

    $services->set(ProtectedResource::class)
        ->factory([service(GatewayAuthConfig::class), 'resource'])
    ;

    $services->set('api_to_mcp.oauth.token_handler', AccessTokenHandlerInterface::class)
        ->factory([service(OAuthTokenHandlerFactory::class), 'create'])
    ;

    // Tokens exchanged for the upstream API: bearer tokens, kept in the memory of the worker and nowhere else.
    // Not a framework.cache pool: those are emptied between two requests (kernel.reset), and their default adapter writes to disk.
    $services->set('api_to_mcp.cache.upstream_tokens', ArrayAdapter::class)
        ->autoconfigure(false)
        ->args(['$deepClone' => false, '$maxItems' => 4096, '$clock' => service('clock')])
    ;

    $services->set('api_to_mcp.oauth.token_exchange', CachedTokenExchange::class)
        ->factory([service(UpstreamTokenExchangeFactory::class), 'create'])
    ;

    $services->set('api_to_mcp.oauth.token_introspection', TokenIntrospectionClient::class)
        ->factory([service(UpstreamTokenExchangeFactory::class), 'createIntrospection'])
    ;

    // Built and thrown away by ApiToMcpBundle::boot(), so a wrong configuration stops the application instead of the first request.
    $services->set('api_to_mcp.boot_check.upstream_base_url', UpstreamBaseUrl::class)
        ->public()
        ->share(false)
    ;

    $services->set('api_to_mcp.boot_check.auth_config', GatewayAuthConfig::class)
        ->public()
        ->share(false)
    ;

    $services->set('api_to_mcp.boot_check.allowed_hosts', AllowedHosts::class)
        ->public()
        ->share(false)
    ;

    $services->set('api_to_mcp.boot_check.legacy_discovery_mode', DiscoveryMode::class)
        ->factory([DiscoveryMode::class, 'fromSetting'])
        ->public()
        ->share(false)
    ;

    // The credential is added below the same-origin check, so a refused request never carries it.
    $services->set(CallerCredentialHttpClient::class)
        ->decorate('api_to_mcp.upstream_client', priority: 10)
        ->arg('$client', service('.inner'))
    ;

    $services->set(NegotiatingHttpClient::class)
        ->decorate('api_to_mcp.upstream_client', priority: 5)
        ->arg('$client', service('.inner'))
    ;

    $services->set(SameOriginHttpClient::class)
        ->decorate('api_to_mcp.upstream_client')
        ->arg('$client', service('.inner'))
    ;

    $services->set(HttpClientDocumentLoader::class)
        ->arg('$httpClient', service('api_to_mcp.upstream_client'))
    ;

    $services->set(Expander::class)
        ->arg('$documentLoader', service(HttpClientDocumentLoader::class))
    ;
};
