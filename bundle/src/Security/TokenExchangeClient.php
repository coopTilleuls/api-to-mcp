<?php

declare(strict_types=1);

namespace ApiToMcp\Security;

use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Trades an access token for another one at the token endpoint of its issuer (RFC 8693 §2), as a confidential client
 * authenticated with HTTP Basic (RFC 6749 §2.3.1). Impersonation only: no actor token is sent.
 *
 * Nothing the authorization server answers on failure is repeated, only an error code out of a known list: an error
 * description may echo the request, which holds the subject token.
 */
final readonly class TokenExchangeClient
{
    private const string GRANT_TYPE = 'urn:ietf:params:oauth:grant-type:token-exchange';
    private const string ACCESS_TOKEN = 'urn:ietf:params:oauth:token-type:access_token';

    private const array SUBJECT_TOKEN_ERRORS = ['invalid_grant', 'invalid_token'];
    private const array ERRORS = [
        'invalid_request', 'invalid_client', 'invalid_grant', 'unauthorized_client', 'unsupported_grant_type', 'invalid_scope',
        'invalid_target', 'invalid_token', 'access_denied', 'server_error', 'temporarily_unavailable',
    ];

    /**
     * @param string|\Closure(): string $tokenEndpoint a closure is called on the first exchange, to discover the endpoint no sooner than needed
     */
    public function __construct(
        private HttpClientInterface $client,
        private string|\Closure $tokenEndpoint,
        private string $clientId,
        #[\SensitiveParameter]
        private string $clientSecret,
    ) {
    }

    /**
     * @throws SubjectTokenRefusedException when the authorization server no longer accepts the subject token
     * @throws TokenExchangeException       for any other reason no token was issued
     */
    public function exchange(#[\SensitiveParameter] string $subjectToken, ?string $audience = null, ?string $resource = null, ?string $scope = null): IssuedToken
    {
        try {
            $endpoint = \is_string($this->tokenEndpoint) ? $this->tokenEndpoint : ($this->tokenEndpoint)();
        } catch (\Throwable $e) {
            throw new TokenExchangeException('The token endpoint of the authorization server could not be found: ' . $e->getMessage(), previous: $e);
        }

        $form = [];
        foreach ([
            'grant_type' => self::GRANT_TYPE,
            'subject_token' => $subjectToken,
            'subject_token_type' => self::ACCESS_TOKEN,
            'requested_token_type' => self::ACCESS_TOKEN,
            'audience' => $audience,
            'resource' => $resource,
            'scope' => $scope,
        ] as $field => $value) {
            if (null !== $value && '' !== $value) {
                $form[$field] = $value;
            }
        }

        try {
            $response = $this->client->request('POST', $endpoint, [
                'max_redirects' => 0,
                'headers' => [
                    'Accept' => 'application/json',
                    'Authorization' => 'Basic ' . base64_encode(urlencode($this->clientId) . ':' . urlencode($this->clientSecret)),
                ],
                'body' => $form,
            ]);
            $status = $response->getStatusCode();
            $body = $response->getContent(false);
        } catch (ExceptionInterface $e) {
            throw new TokenExchangeException('The token endpoint of the authorization server could not be reached.', previous: $e);
        }

        $answer = json_decode($body, true);
        $answer = \is_array($answer) && !array_is_list($answer) ? $answer : null;

        if (200 !== $status) {
            $error = $answer['error'] ?? null;
            $error = \is_string($error) && \in_array($error, self::ERRORS, true) ? $error : null;
            $message = null === $error
                ? \sprintf('The authorization server refused the token exchange (HTTP %d).', $status)
                : \sprintf('The authorization server refused the token exchange: "%s" (HTTP %d).', $error, $status);

            if ($status < 500 && \in_array($error, self::SUBJECT_TOKEN_ERRORS, true)) {
                throw new SubjectTokenRefusedException($message, $error);
            }

            throw new TokenExchangeException($message, $error);
        }

        if (null === $answer) {
            throw new TokenExchangeException('The answer of the token endpoint is not a JSON object.');
        }

        $accessToken = $answer['access_token'] ?? null;
        if (!\is_string($accessToken) || '' === $accessToken) {
            throw new TokenExchangeException('The answer of the token endpoint has no "access_token".');
        }
        if (!\is_string($answer['token_type'] ?? null) || 0 !== strcasecmp($answer['token_type'], 'Bearer')) {
            throw new TokenExchangeException('The token endpoint did not issue a Bearer token.');
        }
        if (isset($answer['issued_token_type']) && self::ACCESS_TOKEN !== $answer['issued_token_type']) {
            throw new TokenExchangeException('The token endpoint did not issue an access token.');
        }

        $expiresIn = $answer['expires_in'] ?? null;

        return new IssuedToken(
            $accessToken,
            is_numeric($expiresIn) && (int) $expiresIn > 0 ? (int) $expiresIn : null,
            \is_string($answer['scope'] ?? null) ? $answer['scope'] : null,
        );
    }
}
