<?php

declare(strict_types=1);

namespace ApiToMcp\Mcp\Format;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * The Accept header of an upstream request: UPSTREAM_ACCEPT when it is set, otherwise every media type the formats
 * read, so that the Content-Type the API answers with selects the format (RFC 9110 section 12.1). The types that say
 * what a resource allows right now are asked for first, then the others, each group in the order of the formats. A wildcard comes last so that an API speaking none of them answers instead of 406.
 */
final readonly class UpstreamAccept
{
    /**
     * @param iterable<ResourceFormat|class-string<ResourceFormat>> $formats
     */
    public function __construct(
        #[AutowireIterator(ResourceFormat::class)]
        private iterable $formats,
        #[Autowire(env: 'UPSTREAM_ACCEPT')]
        private string $configured = '',
    ) {
    }

    public function value(): string
    {
        if ('' !== $this->configured) {
            return $this->configured;
        }

        $mediaTypes = [];
        foreach ($this->formats as $format) {
            $mediaTypes += $format::mediaTypes();
        }

        $accept = [];
        foreach (array_keys(array_filter($mediaTypes) + $mediaTypes) as $rank => $mediaType) {
            $accept[] = 0 === $rank ? $mediaType : \sprintf('%s;q=%.1F', $mediaType, max(0.2, 1 - $rank / 10));
        }

        $accept[] = '*/*;q=0.1';

        return implode(', ', $accept);
    }
}
