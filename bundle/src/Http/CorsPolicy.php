<?php

declare(strict_types=1);

namespace ApiToMcp\Http;

use Symfony\Component\HttpFoundation\Request;

/**
 * Which origins a browser may call the MCP endpoint from (mcp.cors_allow_origins): none by default, a list of exact origins, or any.
 */
final readonly class CorsPolicy
{
    private const string ANY = '*';

    /** @var list<string> */
    private array $origins;

    /** @var array<string, true> */
    private array $allowed;

    /**
     * @param list<?string> $allowOrigins
     */
    public function __construct(
        array $allowOrigins,
        private string $path,
    ) {
        $origins = [];
        $allowed = [];
        foreach ($allowOrigins as $origin) {
            $origin = trim($origin ?? '');
            if ('' !== $origin) {
                $origins[] = $origin;
                $allowed[$origin] = true;
            }
        }

        $this->origins = isset($allowed[self::ANY]) ? [self::ANY] : $origins;
        $this->allowed = $allowed;
    }

    /**
     * @return list<string>
     */
    public function origins(): array
    {
        return $this->origins;
    }

    public function variesOnOrigin(Request $request): bool
    {
        return [] !== $this->origins && [self::ANY] !== $this->origins && $this->isEndpoint($request);
    }

    /**
     * The value of Access-Control-Allow-Origin for this request, null when it gets none. Never an origin that is not in the list.
     */
    public function allowedOrigin(Request $request): ?string
    {
        if (!$this->isEndpoint($request)) {
            return null;
        }
        if ([self::ANY] === $this->origins) {
            return self::ANY;
        }

        $origin = $request->headers->get('Origin');

        return null !== $origin && isset($this->allowed[$origin]) ? $origin : null;
    }

    public function allowsPreflight(Request $request): bool
    {
        return $request->isMethod('OPTIONS')
            && $request->headers->has('Origin')
            && $request->headers->has('Access-Control-Request-Method')
            && null !== $this->allowedOrigin($request);
    }

    private function isEndpoint(Request $request): bool
    {
        $path = $request->getPathInfo();

        return $path === $this->path || str_starts_with($path, rtrim($this->path, '/') . '/');
    }
}
