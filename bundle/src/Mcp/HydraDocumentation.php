<?php

declare(strict_types=1);

namespace ApiToMcp\Mcp;

use ApiToMcp\JsonLd\JsonLdDocument;
use ApiToMcp\JsonLd\JsonLdNode;

/**
 * An expanded API documentation and what every reader looks up in it, indexed once ({@see HydraResponseParser::index()}).
 */
final readonly class HydraDocumentation
{
    /**
     * @param array<string, JsonLdNode> $classes               the supported classes by @id, in documentation order
     * @param array<string, string>     $entrypointLinkClasses entrypoint link name => @id of the class its collection holds
     */
    public function __construct(
        public JsonLdDocument $document,
        public array $classes,
        public array $entrypointLinkClasses,
        public ?string $entrypoint,
    ) {
    }
}
