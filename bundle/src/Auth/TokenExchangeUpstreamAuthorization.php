<?php

declare(strict_types=1);

namespace ApiToMcp\Auth;

use ApiToMcp\Http\UpstreamAuthorization;
use ApiToMcp\Security\CachedTokenExchange;
use ApiToMcp\Security\IssuedToken;
use ApiToMcp\Security\KeyedHash;
use ApiToMcp\Security\SubjectTokenRefusedException;
use ApiToMcp\Security\TokenExchangeException;
use ApiToMcp\Security\TokenExchangeTarget;
use ApiToMcp\Security\TokenIntrospectionClient;
use ApiToMcp\Security\TokenIntrospectionException;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * oauth mode with api_to_mcp.auth.upstream.mode=exchange: the upstream is called with a token the authorization server issued for it in exchange
 * for the caller's (RFC 8693), on the first upstream request of an MCP request. The caller's token only ever goes to the token endpoint,
 * and to the introspection endpoint (RFC 7662) of the same server when the exchange is refused without saying whether the token is at fault.
 */
final readonly class TokenExchangeUpstreamAuthorization implements UpstreamAuthorization
{
    public const string FAILURE_ATTRIBUTE = '_upstream_authorization_failure';
    private const string ISSUED_ATTRIBUTE = '_upstream_tokens_issued';
    /** RFC 8693 §2.2.2 gives this code to an invalid subject token, RFC 6749 §5.2 to a malformed request. */
    private const string AMBIGUOUS_ERROR = 'invalid_request';

    /**
     * @param \Closure(): CachedTokenExchange      $exchange
     * @param \Closure(): TokenIntrospectionClient $introspection
     */
    public function __construct(
        private CurrentCaller $caller,
        private GatewayAuthConfig $config,
        #[AutowireServiceClosure('api_to_mcp.oauth.token_exchange')]
        private \Closure $exchange,
        #[AutowireServiceClosure('api_to_mcp.oauth.token_introspection')]
        private \Closure $introspection,
        private RequestStack $requests,
        private LoggerInterface $logger,
        private KeyedHash $hash,
    ) {
    }

    public function forCurrentCaller(): ?string
    {
        $caller = $this->caller->get();
        if (null === $caller) {
            return null;
        }

        $token = ($this->exchange)()->cached($caller->token, $this->target()) ?? $this->issue($caller);

        return 'Bearer ' . $token->accessToken;
    }

    public function renew(#[\SensitiveParameter] string $refused): ?string
    {
        $caller = $this->caller->get();
        // A token issued for this very request and refused: the upstream does not want it, another one would not do better.
        if (null === $caller || \in_array(self::fingerprint($refused), $this->issuedForThisRequest(), true)) {
            return null;
        }

        $cached = ($this->exchange)()->cached($caller->token, $this->target());
        if (null !== $cached && 'Bearer ' . $cached->accessToken !== $refused) {
            return 'Bearer ' . $cached->accessToken;
        }

        ($this->exchange)()->forget($caller->token, $this->target());

        return 'Bearer ' . $this->issue($caller)->accessToken;
    }

    /**
     * Two tokens of one subject may carry different rights, so what one may read is cached for that token only.
     */
    public function cacheScope(): string
    {
        $caller = $this->caller->get();

        return null === $caller ? '' : '.' . $this->hash->of($caller->token);
    }

    private function issue(AuthenticatedCaller $caller): IssuedToken
    {
        try {
            $issued = ($this->exchange)()->issue($caller->token, $caller->expiresAt, $this->target());
        } catch (SubjectTokenRefusedException $e) {
            $this->logger->notice('The authorization server no longer accepts the token of the caller.', ['error' => $e->error]);

            throw $this->failed(new UpstreamAuthorizationFailed($e->getMessage(), true));
        } catch (TokenExchangeException $e) {
            $context = ['error' => $e->getMessage(), 'cause' => $e->getPrevious()?->getMessage()];

            if (self::AMBIGUOUS_ERROR === $e->error) {
                try {
                    $active = ($this->introspection)()->isActive($caller->token);
                } catch (TokenIntrospectionException $unsettled) {
                    $active = null;
                    $context['introspection'] = $unsettled->getMessage();
                }

                if (false === $active) {
                    $this->logger->notice('The authorization server no longer accepts the token of the caller.', ['error' => $e->error, 'introspection' => 'inactive']);

                    throw $this->failed(new UpstreamAuthorizationFailed($e->getMessage(), true));
                }
                if (true === $active) {
                    $context['introspection'] = 'active';
                }
            }

            $this->logger->error('No token could be obtained for the upstream API.', $context);

            throw $this->failed(new UpstreamAuthorizationFailed('The gateway could not obtain a token for the upstream API. ' . $e->getMessage(), false));
        }

        if (hash_equals($caller->token, $issued->accessToken)) {
            ($this->exchange)()->forget($caller->token, $this->target());
            $this->logger->error('The authorization server answered the token exchange with the token of the caller, which is never sent upstream.');

            throw $this->failed(new UpstreamAuthorizationFailed('The gateway could not obtain a token for the upstream API. The authorization server issued no new token.', false));
        }

        $this->requests->getMainRequest()?->attributes->set(self::ISSUED_ATTRIBUTE, [...$this->issuedForThisRequest(), self::fingerprint('Bearer ' . $issued->accessToken)]);

        return $issued;
    }

    private function failed(UpstreamAuthorizationFailed $failure): UpstreamAuthorizationFailed
    {
        $this->requests->getMainRequest()?->attributes->set(self::FAILURE_ATTRIBUTE, $failure);

        return $failure;
    }

    /**
     * @return list<string>
     */
    private function issuedForThisRequest(): array
    {
        return $this->requests->getMainRequest()?->attributes->get(self::ISSUED_ATTRIBUTE) ?? [];
    }

    private static function fingerprint(#[\SensitiveParameter] string $credential): string
    {
        return hash('sha256', $credential);
    }

    private function target(): TokenExchangeTarget
    {
        $settings = $this->config->exchange();

        return new TokenExchangeTarget($settings->audience, $settings->resource, $settings->scope);
    }
}
