<?php

declare(strict_types=1);

namespace ApiToMcp\JsonLd;

use ML\JsonLD\JsonLD;

final class Expander
{
    public function __construct(
        private readonly HttpClientDocumentLoader $documentLoader,
    ) {
    }

    /**
     * @param string $documentUrl the URL the document was read from, after redirects: its relative IRIs are relative to it
     */
    public function expand(\stdClass $jsonLd, string $documentUrl): JsonLdDocument
    {
        $jsonLd = $this->normalizeContext($jsonLd);

        $expanded = JsonLD::expand($jsonLd, [
            'base' => $documentUrl,
            'documentLoader' => $this->documentLoader,
        ]);

        return JsonLdDocument::fromExpanded($expanded);
    }

    /**
     * Normalize @context arrays that contain full JSON-LD nodes (e.g., API Platform's
     * docs.jsonld inlines the Hydra vocabulary as a node with @id, @type, etc.).
     * sweetrdf/json-ld expects context elements to be URIs or pure context objects.
     */
    private function normalizeContext(\stdClass $jsonLd): \stdClass
    {
        if (!isset($jsonLd->{'@context'}) || !\is_array($jsonLd->{'@context'})) {
            return $jsonLd;
        }

        $normalized = [];
        foreach ($jsonLd->{'@context'} as $entry) {
            if ($entry instanceof \stdClass && isset($entry->{'@context'})) {
                $normalized[] = $entry->{'@context'};
            } else {
                $normalized[] = $entry;
            }
        }

        $jsonLd->{'@context'} = $normalized;

        return $jsonLd;
    }
}
