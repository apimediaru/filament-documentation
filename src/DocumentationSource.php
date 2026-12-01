<?php

namespace ApiMedia\Documentation;

final readonly class DocumentationSource
{
    /** @var list<DocumentationNavigationItem> */
    public array $navigation;

    /** @param array<string, DocumentationChapter> $chapters */
    public function __construct(
        public string $id,
        public string $title,
        public bool $site,
        public array $chapters,
    ) {
        $this->navigation = $this->navigationItems();
    }

    public function chapter(string $path): ?DocumentationChapter
    {
        return $this->chapters[$path] ?? null;
    }

    public function firstChapter(): ?DocumentationChapter
    {
        return $this->navigation[0]->chapter ?? null;
    }

    /** @param array<string, DocumentationChapter> $chapters */
    public function withChapters(array $chapters): self
    {
        return new self($this->id, $this->title, $this->site, $chapters);
    }

    /** @return list<DocumentationNavigationItem> */
    private function navigationItems(?string $parent = null): array
    {
        $items = [];
        foreach ($this->chapters as $chapter) {
            $chapterParent = $chapter->parentSections === []
                ? null
                : $chapter->parentSections[array_key_last($chapter->parentSections)];
            if ($chapterParent !== $parent) {
                continue;
            }
            $items[] = new DocumentationNavigationItem(
                $chapter,
                $chapter->type === DocumentationNodeType::Section ? $this->navigationItems($chapter->slug) : [],
            );
        }

        usort($items, static fn (DocumentationNavigationItem $a, DocumentationNavigationItem $b): int => ($a->chapter->order <=> $b->chapter->order)
            ?: strcmp($a->chapter->slug, $b->chapter->slug));

        return $items;
    }
}
