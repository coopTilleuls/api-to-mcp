<?php

declare(strict_types=1);

namespace ApiToMcp\Controller;

use ApiToMcp\Auth\AuthMode;
use ApiToMcp\Auth\GatewayAuthConfig;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
final readonly class ProtectedResourceMetadataController
{
    private const string ROOT = '/.well-known/oauth-protected-resource';

    public function __construct(private GatewayAuthConfig $config)
    {
    }

    #[Route(self::ROOT, name: 'api_to_mcp_oauth_protected_resource_metadata_root', methods: ['GET'])]
    #[Route(self::ROOT . '/{path}', name: 'api_to_mcp_oauth_protected_resource_metadata', requirements: ['path' => '.+'], methods: ['GET'])]
    public function __invoke(Request $request): JsonResponse
    {
        if (AuthMode::OAuth !== $this->config->mode) {
            throw new NotFoundHttpException();
        }

        $resource = $this->config->resource();
        if (!\in_array($request->getPathInfo(), [self::ROOT, $resource->metadataPath()], true)) {
            throw new NotFoundHttpException();
        }

        return new JsonResponse([
            'resource' => $resource->uri,
            'authorization_servers' => [$this->config->issuer],
            'bearer_methods_supported' => ['header'],
        ], headers: ['Access-Control-Allow-Origin' => '*'])->setEncodingOptions(JsonResponse::DEFAULT_ENCODING_OPTIONS | \JSON_UNESCAPED_SLASHES);
    }
}
