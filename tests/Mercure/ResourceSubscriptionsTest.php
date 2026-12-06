<?php

declare(strict_types=1);

namespace App\Tests\Mercure;

use App\Mercure\ResourceSubscriptions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ResourceSubscriptionsTest extends TestCase
{
    /**
     * @param list<string> $expected
     */
    #[DataProvider('requests')]
    public function testAgreesToTheUrisOfTheRequest(mixed $params, array $expected): void
    {
        $this->assertSame($expected, ResourceSubscriptions::agreed($params));
    }

    /**
     * @return iterable<string, array{mixed, list<string>}>
     */
    public static function requests(): iterable
    {
        yield 'uris' => [['notifications' => ['resourceSubscriptions' => ['https://api.example/books/1', '/books/2']]], ['https://api.example/books/1', '/books/2']];
        yield 'duplicates' => [['notifications' => ['resourceSubscriptions' => ['/a', '/b', '/a']]], ['/a', '/b']];
        yield 'not strings' => [['notifications' => ['resourceSubscriptions' => ['/a', 3, null, ['/b'], '']]], ['/a']];
        yield 'control characters' => [['notifications' => ['resourceSubscriptions' => ["/a\nb", '/c']]], ['/c']];
        yield 'too long' => [['notifications' => ['resourceSubscriptions' => ['/'.str_repeat('a', 512), '/c']]], ['/c']];
        yield 'other types only' => [['notifications' => ['toolsListChanged' => true]], []];
        yield 'not a list' => [['notifications' => ['resourceSubscriptions' => '/a']], []];
        yield 'no filter' => [[], []];
        yield 'no params' => [null, []];
    }

    public function testAgreesToAHundredUrisAtMost(): void
    {
        $uris = array_map(static fn (int $i): string => '/books/'.$i, range(1, 150));

        $this->assertSame(\array_slice($uris, 0, 100), ResourceSubscriptions::agreed(['notifications' => ['resourceSubscriptions' => $uris]]));
    }
}
