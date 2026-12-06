<?php

declare(strict_types=1);

namespace App\Tests\Mercure;

use App\Mercure\HubTokenFactory;
use Jose\Component\Core\AlgorithmManager;
use Jose\Component\Core\JWK;
use Jose\Component\Signature\Algorithm\HS256;
use Jose\Component\Signature\JWSVerifier;
use Jose\Component\Signature\Serializer\CompactSerializer;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class HubTokenFactoryTest extends TestCase
{
    private const string HUB = 'http://php/.well-known/mercure';
    private const string TOPIC = 'urn:mcp:listen:MQ:00000000000000000000000000000000';

    private function factory(): HubTokenFactory
    {
        return new HubTokenFactory(self::HUB, 'https://localhost', 'subscriber-key-subscriber-key-00', 'publisher-key-publisher-key-0000', new MockClock('@1800000000'));
    }

    public function testSubscriberToken(): void
    {
        [$header, $claims] = $this->decode($this->factory()->subscriber(self::TOPIC), 'subscriber-key-subscriber-key-00');

        $this->assertSame(['typ' => 'at+jwt', 'alg' => 'HS256'], $header);
        $this->assertSame('https://localhost', $claims['iss']);
        $this->assertSame(self::HUB, $claims['aud']);
        $this->assertSame(self::TOPIC, $claims['sub']);
        $this->assertNotSame('', $claims['client_id']);
        $this->assertSame(1800000000, $claims['iat']);
        $this->assertSame(1800000060, $claims['exp']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $claims['jti']);
        $this->assertSame([[
            'type' => 'https://mercure.rocks/authorization-detail',
            'actions' => ['subscribe'],
            'topics' => [['match' => self::TOPIC, 'match_type' => 'exact']],
        ]], $claims['authorization_details']);
    }

    public function testSubscriberTokenCarriesThePayloadOfItsSubscription(): void
    {
        [, $claims] = $this->decode($this->factory()->subscriber(self::TOPIC, ['uris' => ['https://api.example/books/1'], 'iat' => 1800000000]), 'subscriber-key-subscriber-key-00');

        $this->assertSame(['uris' => ['https://api.example/books/1'], 'iat' => 1800000000], $claims['authorization_details'][0]['payload']);
    }

    public function testPublisherToken(): void
    {
        [, $claims] = $this->decode($this->factory()->publisher(self::TOPIC), 'publisher-key-publisher-key-0000');

        $this->assertSame(['publish'], $claims['authorization_details'][0]['actions']);
        $this->assertSame([['match' => self::TOPIC, 'match_type' => 'exact']], $claims['authorization_details'][0]['topics']);
        $this->assertSame(self::HUB, $claims['aud']);
    }

    public function testEachKeyOnlySignsItsOwnToken(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->decode($this->factory()->subscriber(self::TOPIC), 'publisher-key-publisher-key-0000');
    }

    /**
     * @return array{array<string, mixed>, array<string, mixed>}
     */
    private function decode(string $token, string $key): array
    {
        $jws = new CompactSerializer()->unserialize($token);
        if (!new JWSVerifier(new AlgorithmManager([new HS256()]))->verifyWithKey($jws, new JWK(['kty' => 'oct', 'k' => rtrim(strtr(base64_encode($key), '+/', '-_'), '=')]), 0)) {
            throw new \InvalidArgumentException('Bad signature');
        }

        return [$jws->getSignature(0)->getProtectedHeader(), json_decode($jws->getPayload(), true, flags: \JSON_THROW_ON_ERROR)];
    }
}
