<?php

namespace ApiMedia\Documentation;

use Illuminate\Support\Str;
use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\Attributes\AttributesExtension;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Extension\GithubFlavoredMarkdownExtension;
use League\CommonMark\Node\Block\Document;
use League\CommonMark\Parser\MarkdownParser;
use League\CommonMark\Renderer\HtmlRenderer;

/** @internal */
final readonly class DocumentationMarkdown
{
    private Environment $environment;

    private Document $document;

    public function __construct(string $markdown)
    {
        $this->environment = new Environment(['attributes' => ['allow' => ['id', 'class']]]);
        $this->environment->addExtension(new CommonMarkCoreExtension);
        $this->environment->addExtension(new GithubFlavoredMarkdownExtension);
        $this->environment->addExtension(new AttributesExtension);
        $this->document = (new MarkdownParser($this->environment))->parse($markdown);
    }

    /** @return list<Link> */
    public function links(): array
    {
        $links = [];
        $walker = $this->document->walker();
        while ($event = $walker->next()) {
            if (! $event->isEntering()) {
                continue;
            }

            $node = $event->getNode();
            if ($node instanceof Image) {
                // Markdown inside an image description renders as alt text.
                $walker->resumeAt($node, false);
            } elseif ($node instanceof Link) {
                $links[] = $node;
            }
        }

        return $links;
    }

    public function html(): string
    {
        $html = (new HtmlRenderer($this->environment))->renderDocument($this->document);

        return Str::of((string) $html)->sanitizeHtml()->value();
    }
}
