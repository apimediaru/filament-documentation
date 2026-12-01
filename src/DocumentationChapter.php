<?php

namespace ApiMedia\Documentation;

use League\CommonMark\Extension\Attributes\Util\AttributesHelper;
use RuntimeException;

final readonly class DocumentationChapter
{
    /**
     * @param  list<string>  $parentSections
     * @param  array<string, array{path: string, fragment: ?string}>  $links
     */
    public function __construct(
        public string $slug,
        public string $title,
        public string $path,
        public string $relativePath,
        public int $order,
        public bool $fallback,
        public DocumentationNodeType $type,
        public array $parentSections = [],
        public array $links = [],
    ) {}

    public function node(string $source): DocumentationNode
    {
        return new DocumentationNode(
            $this->type,
            $source,
            $this->type === DocumentationNodeType::Guide ? null : $this->slug,
        );
    }

    /** @param null|callable(string): ?string $resolveUrl */
    public function html(?callable $resolveUrl = null): string
    {
        $markdown = file_get_contents($this->path);
        if ($markdown === false) {
            throw new RuntimeException("Unable to read documentation chapter: {$this->path}");
        }

        $document = new DocumentationMarkdown($markdown);
        if ($resolveUrl !== null) {
            foreach ($document->links() as $link) {
                $target = $this->links[$link->getUrl()] ?? null;
                if ($target === null) {
                    continue;
                }

                $url = $resolveUrl($target['path']);
                if ($url === null) {
                    foreach ($link->children() as $child) {
                        $link->insertBefore($child);
                    }
                    $link->detach();

                    continue;
                }

                if ($target['fragment'] !== null) {
                    $url .= '#'.$target['fragment'];
                }
                $link->setUrl($url);
                $link->data->set('attributes', AttributesHelper::mergeAttributes($link, ['class' => 'documentation-internal-link']));
            }
        }

        return $document->html();
    }
}
