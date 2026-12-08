<?php

declare(strict_types=1);

namespace ApiToMcp\Auth;

use ApiToMcp\Http\CorsPolicy;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestMatcherInterface;

/**
 * The MCP endpoint, in oauth mode only: the mode is an environment variable read at runtime, so the firewall is always
 * compiled and this matcher decides whether it applies. In the other modes no firewall matches and nothing changes.
 * The CORS preflight of an allowed origin (MCP_CORS_ALLOW_ORIGIN) is left out.
 */
final readonly class OAuthProtectedEndpoint implements RequestMatcherInterface
{
    public function __construct(
        private GatewayAuthConfig $config,
        #[Autowire(param: 'app.mcp.path')]
        private string $path,
        private CorsPolicy $cors,
    ) {
    }

    public function matches(Request $request): bool
    {
        if (AuthMode::OAuth !== $this->config->mode) {
            return false;
        }

        // A preflight never carries credentials: the transport answers it, and nothing else, without a caller.
        if ($this->cors->allowsPreflight($request)) {
            return false;
        }

        $path = $request->getPathInfo();

        return $path === $this->path || str_starts_with($path, rtrim($this->path, '/') . '/');
    }
}
