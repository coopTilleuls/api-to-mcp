<?php

declare(strict_types=1);

namespace ApiToMcp\Security;

use Jose\Component\Core\AlgorithmManager;
use Jose\Component\Signature\Algorithm\EdDSA;
use Jose\Component\Signature\Algorithm\ES256;
use Jose\Component\Signature\Algorithm\ES384;
use Jose\Component\Signature\Algorithm\ES512;
use Jose\Component\Signature\Algorithm\PS256;
use Jose\Component\Signature\Algorithm\PS384;
use Jose\Component\Signature\Algorithm\PS512;
use Jose\Component\Signature\Algorithm\RS256;
use Jose\Component\Signature\Algorithm\RS384;
use Jose\Component\Signature\Algorithm\RS512;

/**
 * The JWS algorithms a resource server may accept from an authorization server it shares no secret with: "none" and HMAC are left out on purpose.
 */
final class AsymmetricSignatureAlgorithms
{
    private const array CLASSES = [
        'RS256' => RS256::class, 'RS384' => RS384::class, 'RS512' => RS512::class,
        'PS256' => PS256::class, 'PS384' => PS384::class, 'PS512' => PS512::class,
        'ES256' => ES256::class, 'ES384' => ES384::class, 'ES512' => ES512::class,
        'EdDSA' => EdDSA::class,
    ];

    /**
     * @return list<string>
     */
    public static function names(): array
    {
        return array_keys(self::CLASSES);
    }

    /**
     * @param list<string> $names
     */
    public static function manager(array $names): AlgorithmManager
    {
        $algorithms = [];
        foreach ($names as $name) {
            $class = self::CLASSES[$name] ?? throw new \InvalidArgumentException(\sprintf('"%s" is not an asymmetric JWS algorithm (%s).', $name, implode(', ', self::names())));
            $algorithms[] = new $class();
        }

        if ([] === $algorithms) {
            throw new \InvalidArgumentException('At least one JWS algorithm is required.');
        }

        return new AlgorithmManager($algorithms);
    }
}
