<?php

namespace ApiMedia\Documentation;

final readonly class DocumentationCatalogFile
{
    /**
     * @param  list<string>  $parents
     * @param  list<string>  $anchors
     * @param  list<string>  $rawLinks
     * @param  array<string, array{path: string, fragment: ?string}>  $links
     */
    public function __construct(
        public string $title,
        public string $path,
        public string $relative,
        public int $order,
        public DocumentationNodeType $type,
        public array $parents,
        public array $anchors,
        public array $rawLinks,
        public array $links = [],
    ) {}

    public function withLink(string $target, string $canonicalPath, ?string $fragment): self
    {
        return new self(
            title: $this->title,
            path: $this->path,
            relative: $this->relative,
            order: $this->order,
            type: $this->type,
            parents: $this->parents,
            anchors: $this->anchors,
            rawLinks: $this->rawLinks,
            links: [...$this->links, $target => ['path' => $canonicalPath, 'fragment' => $fragment]],
        );
    }
}
