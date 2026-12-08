<?php

declare(strict_types=1);

namespace ApiToMcp\Security;

use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Asks an authorization server whether a token is active (RFC 7662 §2), as a confidential client authenticated with HTTP Basic (RFC 6749 §2.3.1).
 *
 * Only "active" is read. Nothing else of the answer is kept or repeated: it holds the claims of the token.
 */
final readonly class TokenIntrospectionClient
{
    /**
     * @param string|\Closure(): string $introspectionEndpoint a closure is called on the first introspection, to discover the endpoint no sooner than needed
     */
    public function __construct(
        private HttpClientInterface $client,
        private string|\Closure $introspectionEndpoint,
        private string $clientId,
        #[\SensitiveParameter]
        private string $clientSecret,
    ) {
    }

    /**
     * @throws TokenIntrospectionException when the authorization server did not say
     */
    public function isActive(#[\SensitiveParameter] string $token, string $tokenTypeHint = 'access_token'): bool
    {
        try {
            $endpoint = \is_string($this->introspectionEndpoint) ? $this->introspectionEndpoint : ($this->introspectionEndpoint)();
        } catch (\Throwable $e) {
            throw new TokenIntrospectionException('The introspection endpoint of the authorization server could not be found: ' . $e->getMessage(), previous: $e);
        }

        try {
            $response = $this->client->request('POST', $endpoint, [
                'max_redirects' => 0,
                'headers' => [
                    'Accept' => 'application/json',
                    'Authorization' => 'Basic ' . base64_encode(urlencode($this->clientId) . ':' . urlencode($this->clientSecret)),
                ],
                'body' => ['token' => $token, 'token_type_hint' => $tokenTypeHint],
            ]);
            $status = $response->getStatusCode();
            $body = $response->getContent(false);
        } catch (ExceptionInterface $e) {
            throw new TokenIntrospectionException('The introspection endpoint of the authorization server could not be reached.', previous: $e);
        }

        if (200 !== $status) {
            throw new TokenIntrospectionException(\sprintf('The authorization server refused the token introspection (HTTP %d).', $status));
        }

        $answer = json_decode($body, true);
        if (!\is_array($answer) || array_is_list($answer)) {
            throw new TokenIntrospectionException('The answer of the introspection endpoint is not a JSON object.');
        }
        if (!\is_bool($answer['active'] ?? null)) {
            throw new TokenIntrospectionException('The answer of the introspection endpoint has no boolean "active".');
        }

        return $answer['active'];
    }
}
