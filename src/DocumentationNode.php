<?php

namespace ApiMedia\Documentation;

final readonly class DocumentationNode
{
    public function __construct(
        public DocumentationNodeType $type,
        public string $source,
        public ?string $path = null,
    ) {}
}
