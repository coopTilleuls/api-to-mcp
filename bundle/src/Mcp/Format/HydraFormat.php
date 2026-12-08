<?php

declare(strict_types=1);

namespace ApiToMcp\Mcp\Format;

use ApiToMcp\JsonLd\Expander;
use ApiToMcp\JsonLd\JsonLdDocument;
use ApiToMcp\JsonLd\Vocab;
use ApiToMcp\Mcp\ApiDocumentation;
use ApiToMcp\Mcp\DescribedResource;
use ApiToMcp\Mcp\HydraResponseParser;
use ApiToMcp\Mcp\OperationDescription;
use ApiToMcp\Mcp\PotentialActionReader;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Class-level operations from docs.jsonld, replaced by the resource's inline hydra:operation when it carries any,
 * and its hydra:search as the GET operation. schema.org potentialAction nodes come on top as named actions.
 */
#[AsTaggedItem(priority: 30)]
final readonly class HydraFormat implements ResourceFormat
{
    public function __construct(
        private Expander $expander,
        private HydraResponseParser $parser,
        private ApiDocumentation $documentation,
        private PotentialActionReader $actionReader,
        private LoggerInterface $logger,
    ) {
    }

    public static function mediaTypes(): array
    {
        return ['application/ld+json' => true];
    }

    /**
     * A body carrying @context is JSON-LD whatever its Content-Type says.
     */
    public function supports(ResponseInterface $response, \stdClass|array|null $body): bool
    {
        return $body instanceof \stdClass && ('application/ld+json' === MediaType::of($response) || property_exists($body, '@context'));
    }

    public function describe(string $uri, ResponseInterface $response, \stdClass|array|null $body): DescribedResource
    {
        \assert($body instanceof \stdClass);
        $resource = $body;

        try {
            // sweetrdf/json-ld strips @context from its input
            $expanded = $this->expander->expand(clone $resource, (string) $response->getInfo('url'));
        } catch (\Throwable $e) {
            $this->logger->warning('JSON-LD expansion failed, no operations described', ['uri' => $uri, 'error' => $e->getMessage()]);
            $expanded = new JsonLdDocument([]);
        }

        $self = \is_string($resource->{'@id'} ?? null) ? $resource->{'@id'} : $uri;
        $types = $expanded->first()?->types() ?? [];
        $isCollection = \in_array(Vocab::COLLECTION, $types, true);
        $docs = $this->documentation->forResponse($response);

        $classOperations = ['collection' => [], 'member' => []];
        if (null !== $docs) {
            $candidates = [];
            foreach ($isCollection ? [] : $types as $type) {
                if (Vocab::COLLECTION !== $type) {
                    $candidates[] = $type;
                }
            }

            if (null !== $managedClass = $this->parser->resolveManagedClass($expanded, $resource)) {
                $candidates[] = $managedClass;
            }

            $classOperations = $this->parser->describeClassOperations($docs, $candidates);
        }

        $inline = $this->parser->describeInlineOperations($expanded, $docs);
        $operations = [] !== $inline ? $inline : $classOperations[$isCollection ? 'collection' : 'member'];

        if (null !== $search = $this->parser->describeSearch($expanded)) {
            $operations[] = $search;
        }

        return new DescribedResource(
            uri: $self,
            resource: $resource,
            operations: self::onePerMethod($operations),
            memberOperations: $isCollection ? self::onePerMethod($classOperations['member']) : [],
            actions: $this->actionReader->read($expanded, (string) $response->getInfo('url')),
        );
    }

    /**
     * @param list<OperationDescription> $operations
     *
     * @return list<OperationDescription> the last description of each method wins
     */
    private static function onePerMethod(array $operations): array
    {
        $byMethod = [];
        foreach ($operations as $operation) {
            $byMethod[$operation->method] = $operation;
        }

        return array_values($byMethod);
    }
}
