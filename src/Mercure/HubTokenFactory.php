<?php

declare(strict_types=1);

namespace App\Mercure;

use Jose\Component\Core\AlgorithmManager;
use Jose\Component\Core\JWK;
use Jose\Component\Signature\Algorithm\HS256;
use Jose\Component\Signature\JWSBuilder;
use Jose\Component\Signature\Serializer\CompactSerializer;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\Clock;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class HubTokenFactory
{
    private const int LIFETIME = 60;

    public function __construct(
        #[Autowire(env: 'MERCURE_URL')]
        private string $hubUrl,
        #[Autowire(env: 'MERCURE_JWT_ISSUER')]
        private string $issuer,
        #[\SensitiveParameter]
        #[Autowire(env: 'MERCURE_SUBSCRIBER_JWT_KEY')]
        private string $subscriberKey,
        #[\SensitiveParameter]
        #[Autowire(env: 'MERCURE_PUBLISHER_JWT_KEY')]
        private string $publisherKey,
        private ClockInterface $clock = new Clock(),
    ) {
    }

    /**
     * @param array<string, mixed>|null $payload what the hub's subscription API shows for the subscriptions opened with this token
     */
    public function subscriber(string $topic, ?array $payload = null): string
    {
        return $this->token($topic, 'subscribe', $this->subscriberKey, $payload);
    }

    public function publisher(string $topic): string
    {
        return $this->token($topic, 'publish', $this->publisherKey);
    }

    /**
     * @param array<string, mixed>|null $payload
     */
    private function token(string $topic, string $action, #[\SensitiveParameter] string $key, ?array $payload = null): string
    {
        $now = $this->clock->now()->getTimestamp();
        $claims = [
            'iss' => $this->issuer,
            'aud' => $this->hubUrl,
            'sub' => $topic,
            'client_id' => 'hydra-gateway',
            'iat' => $now,
            'exp' => $now + self::LIFETIME,
            'jti' => bin2hex(random_bytes(16)),
            'authorization_details' => [[
                'type' => 'https://mercure.rocks/authorization-detail',
                'actions' => [$action],
                'topics' => [['match' => $topic, 'match_type' => 'exact']],
                ...(null === $payload ? [] : ['payload' => $payload]),
            ]],
        ];

        $jws = new JWSBuilder(new AlgorithmManager([new HS256()]))
            ->withPayload(json_encode($claims, \JSON_THROW_ON_ERROR))
            ->addSignature(new JWK(['kty' => 'oct', 'k' => rtrim(strtr(base64_encode($key), '+/', '-_'), '=')]), ['typ' => 'at+jwt', 'alg' => 'HS256'])
            ->build();

        return new CompactSerializer()->serialize($jws, 0);
    }
}
