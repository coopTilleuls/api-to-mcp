<?php

declare(strict_types=1);

namespace ApiToMcp\Tests\Security;

use Jose\Component\Core\AlgorithmManager;
use Jose\Component\Core\JWK;
use Jose\Component\Core\Util\RSAKey;
use Jose\Component\KeyManagement\JWKFactory;
use Jose\Component\Signature\Algorithm\HS256;
use Jose\Component\Signature\Algorithm\RS256;
use Jose\Component\Signature\JWSBuilder;
use Jose\Component\Signature\Serializer\CompactSerializer;

/**
 * Mints really signed tokens the way an authorization server would, and the forgeries a resource server must refuse.
 */
final class TokenMint
{
    public static function rsaKey(string $kid): JWK
    {
        return JWKFactory::createRSAKey(2048, ['alg' => 'RS256', 'use' => 'sig', 'kid' => $kid]);
    }

    /**
     * @param array<mixed>         $claims a JWT payload is an object: a test may want a list
     * @param array<string, mixed> $header
     */
    public static function rs256(JWK $key, array $claims, array $header = []): string
    {
        $jws = new JWSBuilder(new AlgorithmManager([new RS256()]))->create()
            ->withPayload(json_encode($claims, \JSON_THROW_ON_ERROR))
            ->addSignature($key, ['alg' => 'RS256', 'kid' => $key->get('kid'), 'typ' => 'JWT'] + $header)
            ->build()
        ;

        return new CompactSerializer()->serialize($jws, 0);
    }

    /**
     * @param array<string, mixed> $claims
     */
    public static function unsigned(JWK $key, array $claims): string
    {
        return self::base64Url(json_encode(['alg' => 'none', 'kid' => $key->get('kid'), 'typ' => 'JWT'], \JSON_THROW_ON_ERROR)) . '.' . self::base64Url(json_encode($claims, \JSON_THROW_ON_ERROR)) . '.';
    }

    /**
     * The key confusion forgery: HMAC keyed with the published public key.
     *
     * @param array<string, mixed> $claims
     */
    public static function hs256WithPublicKey(JWK $key, array $claims): string
    {
        $secret = new JWK(['kty' => 'oct', 'k' => self::base64Url(RSAKey::createFromJWK($key->toPublic())->toPEM())]);
        $jws = new JWSBuilder(new AlgorithmManager([new HS256()]))->create()
            ->withPayload(json_encode($claims, \JSON_THROW_ON_ERROR))
            ->addSignature($secret, ['alg' => 'HS256', 'kid' => $key->get('kid'), 'typ' => 'JWT'])
            ->build()
        ;

        return new CompactSerializer()->serialize($jws, 0);
    }

    private static function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
