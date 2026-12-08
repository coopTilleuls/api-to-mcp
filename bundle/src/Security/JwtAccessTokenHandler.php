<?php

declare(strict_types=1);

namespace ApiToMcp\Security;

use Jose\Component\Checker\AlgorithmChecker;
use Jose\Component\Checker\ClaimCheckerManager;
use Jose\Component\Checker\ExpirationTimeChecker;
use Jose\Component\Checker\HeaderCheckerManager;
use Jose\Component\Checker\IssuedAtChecker;
use Jose\Component\Checker\IssuerChecker;
use Jose\Component\Checker\NotBeforeChecker;
use Jose\Component\Core\AlgorithmManager;
use Jose\Component\Core\JWKSet;
use Jose\Component\Signature\JWS;
use Jose\Component\Signature\JWSTokenSupport;
use Jose\Component\Signature\JWSVerifier;
use Jose\Component\Signature\Serializer\CompactSerializer;
use Jose\Component\Signature\Serializer\JWSSerializerManager;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Security\Core\Exception\AuthenticationServiceException;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Http\AccessToken\AccessTokenHandlerInterface;
use Symfony\Component\Security\Http\AccessToken\Oidc\Exception\InvalidSignatureException;
use Symfony\Component\Security\Http\AccessToken\Oidc\Exception\MissingClaimException;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Verifies a JWT access token against the keys its issuer publishes: signature with an allowed algorithm, exp/nbf/iat with a clock skew,
 * issuer, and any claim the provider needs pinned. The audience is left to {@see AudienceTokenHandler}.
 * An issuer that cannot be reached is an {@see AuthenticationServiceException}, not a refused token.
 *
 * The keys only ever come from the metadata document of the configured issuer ({@see AuthorizationServerMetadata}): nothing the token names (jku, x5u, jwk, iss) is fetched or trusted.
 */
final readonly class JwtAccessTokenHandler implements AccessTokenHandlerInterface
{
    private const int KEYS_TTL = 3600;

    private string $cacheKey;

    /**
     * @param array<string, mixed> $requiredClaims  claim name => the exact value an accepted token carries
     * @param int                  $refetchCooldown seconds between two key fetches forced by an unknown "kid"
     */
    public function __construct(
        private HttpClientInterface $client,
        private CacheInterface $cache,
        private string $issuer,
        private AlgorithmManager $algorithms,
        private array $requiredClaims = [],
        private string $claim = 'sub',
        private int $allowedTimeDrift = 30,
        private int $refetchCooldown = 60,
        private ?LoggerInterface $logger = null,
        private ClockInterface $clock = new Clock(),
    ) {
        $this->cacheKey = 'jwt_access_token_keys.' . hash('xxh128', $issuer);
    }

    public function getUserBadgeFrom(#[\SensitiveParameter] string $accessToken): UserBadge
    {
        try {
            $jws = new JWSSerializerManager([new CompactSerializer()])->unserialize($accessToken);
            $claims = $this->verifySignature($jws, $this->keySetFor($jws));
            $this->verifyClaims($claims);

            $identifier = $claims[$this->claim] ?? null;
            if (!\is_string($identifier) || '' === $identifier) {
                throw new MissingClaimException(\sprintf('"%s" claim not found.', $this->claim));
            }

            return new UserBadge($identifier, null, $claims);
        } catch (HttpClientExceptionInterface $e) {
            // Not the caller's fault, and a 401 would send it to authenticate again for nothing: the failure handler answers 503.
            $this->logger?->error('The identity provider could not be reached to validate an access token.', ['error' => $e->getMessage(), 'exception' => $e::class]);

            throw new AuthenticationServiceException('The identity provider could not be reached.');
        } catch (\Throwable $e) {
            // A refused token is the caller's problem: notice. Neither the token nor a trace, whose arguments would hold it.
            $this->logger?->notice('Refused an access token.', ['error' => $e->getMessage(), 'exception' => $e::class]);

            throw new BadCredentialsException('Invalid credentials.');
        }
    }

    /**
     * The cached key set, fetched again once when it does not hold the token's "kid": the issuer rotated its keys.
     * The cooldown keeps a stream of forged "kid" values from becoming a stream of requests to the issuer.
     */
    private function keySetFor(JWS $jws): JWKSet
    {
        $keySet = $this->cachedKeySet();

        $signature = $jws->getSignature(0);
        $kid = $signature->hasProtectedHeaderParameter('kid') ? $signature->getProtectedHeaderParameter('kid') : null;
        if (!\is_string($kid) || $keySet->has($kid)) {
            return $keySet;
        }

        $coolingDown = true;
        $this->cache->get($this->cacheKey . '.refetched', function (ItemInterface $item) use (&$coolingDown): bool {
            $item->expiresAfter($this->refetchCooldown);
            $coolingDown = false;

            return true;
        });
        if ($coolingDown) {
            return $keySet;
        }

        try {
            return $this->cachedKeySet(\INF);
        } catch (HttpClientExceptionInterface|\UnexpectedValueException|\RuntimeException $e) {
            // The token is checked against the known keys, which a failed fetch left in the cache: its fault, not the issuer's, if none matches.
            $this->logger?->warning('The keys of the identity provider could not be fetched again, the known ones are kept.', ['error' => $e->getMessage(), 'exception' => $e::class]);

            return $keySet;
        }
    }

    private function cachedKeySet(?float $beta = null): JWKSet
    {
        return JWKSet::createFromKeyData(['keys' => $this->cache->get($this->cacheKey, $this->discoverKeys(...), $beta)]);
    }

    /**
     * @return list<array<array-key, mixed>>
     */
    private function discoverKeys(ItemInterface $item): array
    {
        $jwksUri = new AuthorizationServerMetadata($this->client)->endpoint($this->issuer, 'jwks_uri');

        $keys = $this->client->request('GET', $jwksUri, ['max_redirects' => 0])->toArray()['keys'] ?? null;
        if (!\is_array($keys)) {
            throw new \RuntimeException('The "keys" are missing from the JWKS document.');
        }

        $item->expiresAfter(self::KEYS_TTL);

        $signing = [];
        foreach ($keys as $key) {
            if (\is_array($key) && 'enc' !== ($key['use'] ?? null)) {
                $signing[] = $key;
            }
        }

        return $signing;
    }

    /**
     * @return array<array-key, mixed>
     */
    private function verifySignature(JWS $jws, JWKSet $keySet): array
    {
        new HeaderCheckerManager([new AlgorithmChecker($this->algorithms->list(), true)], [new JWSTokenSupport()])->check($jws, 0, ['alg']);

        if (!new JWSVerifier($this->algorithms)->verify($jws, $keySet, 0)->isVerified()) {
            throw new InvalidSignatureException();
        }

        $claims = json_decode($jws->getPayload() ?? '', true, flags: \JSON_THROW_ON_ERROR);
        if (!\is_array($claims) || array_is_list($claims)) {
            throw new \UnexpectedValueException('The token payload is not a claims object.');
        }

        return $claims;
    }

    /**
     * @param array<array-key, mixed> $claims
     */
    private function verifyClaims(array $claims): void
    {
        new ClaimCheckerManager([
            new IssuedAtChecker(clock: $this->clock, allowedTimeDrift: $this->allowedTimeDrift),
            new NotBeforeChecker(clock: $this->clock, allowedTimeDrift: $this->allowedTimeDrift),
            new ExpirationTimeChecker(clock: $this->clock, allowedTimeDrift: $this->allowedTimeDrift),
            new IssuerChecker([$this->issuer]),
        ])->check($claims, ['exp', 'iss']);

        foreach ($this->requiredClaims as $name => $value) {
            if (!\array_key_exists($name, $claims) || $claims[$name] !== $value) {
                throw new BadCredentialsException(\sprintf('The "%s" claim does not have the required value.', $name));
            }
        }
    }
}
