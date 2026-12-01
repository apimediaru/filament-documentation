<?php

namespace ApiMedia\Documentation;

final readonly class DocumentationNavigationItem
{
    /** @param list<self> $children */
    public function __construct(
        public DocumentationChapter $chapter,
        public array $children,
    ) {}
}
