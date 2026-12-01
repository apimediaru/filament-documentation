<?php

namespace ApiMedia\Documentation;

use Collator;
use Composer\InstalledVersions;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final class DocumentationCatalog
{
    /** @param array<string, string>|null $packagePaths */
    public function __construct(
        private ?string $rootPath = null,
        private ?array $packagePaths = null,
    ) {}

    /** @return array<string, DocumentationSource> */
    public function sources(string $locale, array $excluded = []): array
    {
        $root = realpath($this->rootPath ?? base_path());
        $paths = $this->packagePaths ?? $this->installedPaths();
        $paths = ['@root' => $root, ...$paths];
        $sources = [];
        $seen = [];

        foreach ($paths as $package => $path) {
            $base = realpath($path);
            if ($base === false || isset($seen[$base])) {
                continue;
            }
            $seen[$base] = true;
            $manifest = $base.'/composer.json';
            if (! is_file($manifest)) {
                continue;
            }
            $metadata = json_decode(file_get_contents($manifest), true, flags: JSON_THROW_ON_ERROR);
            $definition = $metadata['extra']['apimediaru']['documentation'] ?? null;
            if ($definition === null) {
                continue;
            }
            if (! is_array($definition)
                || ! is_string($definition['id'] ?? null)
                || ! preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $definition['id'])
                || ! is_array($definition['title'] ?? null)
                || ! is_string($definition['title']['ru'] ?? null)
                || ! is_string($definition['path'] ?? null)) {
                throw new InvalidArgumentException("Invalid documentation declaration in {$package}.");
            }
            $id = $definition['id'];
            if (isset($sources[$id])) {
                throw new InvalidArgumentException("Duplicate documentation source {$id} in {$package}.");
            }
            $directory = realpath($base.'/'.$definition['path']);
            if ($directory === false || ! is_dir($directory) || ! str_starts_with($directory, $base.DIRECTORY_SEPARATOR)) {
                throw new InvalidArgumentException("Invalid documentation directory in {$package}.");
            }
            $title = $definition['title'][$locale] ?? $definition['title']['ru'];
            if (! is_string($title) || trim($title) === '') {
                throw new InvalidArgumentException("Invalid documentation title in {$package}.");
            }
            $sources[$id] = new DocumentationSource(
                $id, $title, $base === $root,
                $this->chapters($directory, $locale),
            );
        }

        $sources = array_diff_key($sources, array_fill_keys($excluded, true));
        $collator = new Collator($locale);
        uasort($sources, static function (DocumentationSource $a, DocumentationSource $b) use ($collator): int {
            return ($b->site <=> $a->site)
                ?: ($collator->compare($a->title, $b->title) ?: strcmp($a->id, $b->id));
        });

        return $sources;
    }

    public function chapter(string $source, string $chapter, string $locale, array $excluded = []): ?DocumentationChapter
    {
        $sources = $this->sources($locale, $excluded);

        return isset($sources[$source]) ? $sources[$source]->chapter($chapter) : null;
    }

    public function validate(): void
    {
        $this->sources('ru');
    }

    /** @return array<string, string> */
    private function installedPaths(): array
    {
        $paths = [];
        foreach (InstalledVersions::getInstalledPackages() as $package) {
            $path = InstalledVersions::getInstallPath($package);
            if ($path !== null) {
                $paths[$package] = $path;
            }
        }

        return $paths;
    }

    /** @return array<string, DocumentationChapter> */
    private function chapters(string $directory, string $locale): array
    {
        $russian = $this->languageFiles($directory, 'ru', true);
        $english = $this->languageFiles($directory, 'en', false);

        foreach ($english as $path => $translation) {
            $original = $russian[$path] ?? null;
            if ($original === null) {
                throw new InvalidArgumentException("English documentation has no Russian original: {$translation['relative']}");
            }
            if ($original['relative'] !== $translation['relative']) {
                throw new InvalidArgumentException("Mismatched documentation translations: {$translation['relative']}");
            }
            $originalAnchors = $original['anchors'];
            $translationAnchors = $translation['anchors'];
            sort($originalAnchors);
            sort($translationAnchors);
            if ($originalAnchors !== $translationAnchors) {
                throw new InvalidArgumentException("Mismatched documentation anchors: {$translation['relative']}");
            }
        }

        $chapters = [];
        foreach ($russian as $path => $original) {
            $translation = $english[$path] ?? null;
            $file = $locale === 'en' && $translation !== null ? $translation : $original;
            $chapters[$path] = new DocumentationChapter(
                $path,
                $file['title'],
                $file['path'],
                $file['relative'],
                $file['order'],
                $locale === 'en' && $translation === null,
                $file['type'],
                $file['parents'],
                $file['links'],
            );
        }
        uasort($chapters, static fn (DocumentationChapter $a, DocumentationChapter $b): int => ($a->order <=> $b->order) ?: strcmp($a->slug, $b->slug));

        return $chapters;
    }

    /**
     * @return array<string, array{
     *     title: string, path: string, relative: string, order: int,
     *     type: DocumentationNodeType, parents: list<string>, anchors: list<string>,
     *     rawLinks: list<string>, links: array<string, array{path: string, fragment: ?string}>
     * }>
     */
    private function languageFiles(string $directory, string $language, bool $requireIndexes): array
    {
        $languageDirectory = $directory.'/'.$language;
        $languageRoot = realpath($languageDirectory);
        if ($languageRoot === false) {
            return [];
        }
        $documentationRoot = realpath($directory);
        if ($documentationRoot === false || ! str_starts_with($languageRoot, $documentationRoot.DIRECTORY_SEPARATOR)) {
            throw new InvalidArgumentException("Documentation language directory escapes its source: {$languageDirectory}");
        }

        $files = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($languageRoot, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST,
        );

        foreach ($iterator as $item) {
            $path = $item->getPathname();
            $resolved = realpath($path);
            if ($resolved === false || ! str_starts_with($resolved, $languageRoot.DIRECTORY_SEPARATOR)) {
                throw new InvalidArgumentException("Documentation path escapes its source: {$path}");
            }
            if ($item->isLink()) {
                throw new InvalidArgumentException("Documentation symlinks are not supported: {$path}");
            }
            if ($item->isDir()) {
                if ($requireIndexes && ! is_file($resolved.'/_index.md')) {
                    throw new InvalidArgumentException("Missing documentation section index: {$path}/_index.md");
                }

                continue;
            }
            if (strtolower($item->getExtension()) !== 'md') {
                continue;
            }

            $relative = str_replace('\\', '/', substr($path, strlen($languageRoot) + 1));
            $directorySegments = dirname($relative) === '.' ? [] : explode('/', dirname($relative));
            $sectionPaths = [];
            $sectionOrders = [];
            $canonicalSegments = [];
            foreach ($directorySegments as $segment) {
                [$slug, $order] = $this->orderedSegment($segment, $path);
                $canonicalSegments[] = $slug;
                $sectionPaths[] = implode('/', $canonicalSegments);
                $sectionOrders[] = $order;
            }

            $filename = pathinfo($relative, PATHINFO_FILENAME);
            if ($filename === '_index') {
                $canonical = implode('/', $canonicalSegments);
                $type = $canonical === '' ? DocumentationNodeType::Guide : DocumentationNodeType::Section;
                $parents = $type === DocumentationNodeType::Section ? array_slice($sectionPaths, 0, -1) : [];
                $order = $sectionOrders === [] ? -1 : $sectionOrders[array_key_last($sectionOrders)];
            } else {
                [$slug, $order] = $this->orderedSegment($filename, $path);
                $canonical = implode('/', [...$canonicalSegments, $slug]);
                $type = DocumentationNodeType::Chapter;
                $parents = $sectionPaths;
            }

            if (isset($files[$canonical])) {
                throw new InvalidArgumentException("Duplicate documentation path: {$path}");
            }

            $markdown = file_get_contents($resolved);
            if ($markdown === false || ! preg_match('/^#[ \t]+(.+)$/m', $markdown, $heading)) {
                throw new InvalidArgumentException("Missing chapter heading: {$path}");
            }
            $title = trim((string) preg_replace('/[ \t]+\{#[a-z][a-z0-9_-]*\}[ \t]*$/i', '', $heading[1]));
            if ($title === '') {
                throw new InvalidArgumentException("Missing chapter heading: {$path}");
            }

            preg_match_all('/^#{1,6}[ \t]+.+?[ \t]+\{#([a-z][a-z0-9_-]*)\}[ \t]*$/mi', $markdown, $anchorMatches);
            $anchors = $anchorMatches[1];
            if (count($anchors) !== count(array_unique($anchors))) {
                throw new InvalidArgumentException("Duplicate documentation anchor: {$path}");
            }
            $targets = [];
            foreach ((new DocumentationMarkdown($markdown))->links() as $link) {
                $targets[] = $link->getUrl();
            }

            $files[$canonical] = [
                'title' => $title,
                'path' => $resolved,
                'relative' => $relative,
                'order' => $order,
                'type' => $type,
                'parents' => $parents,
                'anchors' => $anchors,
                'rawLinks' => $targets,
                'links' => [],
            ];
        }

        return $this->resolveLinks($files, $language);
    }

    /** @return array{string, int} */
    private function orderedSegment(string $segment, string $path): array
    {
        $ordered = preg_match('/^(\d+)[-_](.+)$/D', $segment, $matches);
        $slug = Str::slug($ordered ? $matches[2] : $segment);
        if ($slug === '') {
            throw new InvalidArgumentException("Invalid documentation path: {$path}");
        }

        return [$slug, $ordered ? (int) $matches[1] : 0];
    }

    /**
     * @param array<string, array{
     *     title: string, path: string, relative: string, order: int,
     *     type: DocumentationNodeType, parents: list<string>, anchors: list<string>,
     *     rawLinks: list<string>, links: array<string, array{path: string, fragment: ?string}>
     * }> $files
     * @return array<string, array{
     *     title: string, path: string, relative: string, order: int,
     *     type: DocumentationNodeType, parents: list<string>, anchors: list<string>,
     *     rawLinks: list<string>, links: array<string, array{path: string, fragment: ?string}>
     * }>
     */
    private function resolveLinks(array $files, string $language): array
    {
        $byRelativePath = [];
        foreach ($files as $canonical => $file) {
            $byRelativePath[$file['relative']] = $canonical;
        }

        foreach ($files as $canonical => $file) {
            foreach ($file['rawLinks'] as $target) {
                if (str_starts_with($target, '#')) {
                    $this->assertAnchor($target, $file, $file['path']);

                    continue;
                }

                $url = parse_url($target);
                if ($url === false || isset($url['scheme']) || isset($url['host']) || str_starts_with($target, '/')) {
                    continue;
                }
                $targetPath = $url['path'] ?? '';
                if (strtolower(pathinfo($targetPath, PATHINFO_EXTENSION)) !== 'md') {
                    continue;
                }
                if (isset($url['query'])) {
                    throw new InvalidArgumentException("Documentation links cannot contain a query: {$file['path']}");
                }

                $relativeTarget = $this->normalizeRelativePath(dirname($file['relative']), rawurldecode($targetPath));
                $targetCanonical = $byRelativePath[$relativeTarget] ?? null;
                if ($targetCanonical === null) {
                    throw new InvalidArgumentException("Missing {$language} documentation link target {$target} in {$file['path']}");
                }
                $fragment = $url['fragment'] ?? null;
                if ($fragment !== null) {
                    $this->assertAnchor('#'.$fragment, $files[$targetCanonical], $file['path']);
                }
                $files[$canonical]['links'][$target] = ['path' => $targetCanonical, 'fragment' => $fragment];
            }
        }

        return $files;
    }

    /** @param array{anchors: list<string>} $file */
    private function assertAnchor(string $fragment, array $file, string $sourcePath): void
    {
        $anchor = substr($fragment, 1);
        if (! preg_match('/^[a-z][a-z0-9_-]*$/D', $anchor) || ! in_array($anchor, $file['anchors'], true)) {
            throw new InvalidArgumentException("Missing documentation anchor {$fragment} in {$sourcePath}");
        }
    }

    private function normalizeRelativePath(string $directory, string $path): string
    {
        $segments = [];
        foreach (explode('/', ($directory === '.' ? '' : $directory).'/'.$path) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                if ($segments === []) {
                    throw new InvalidArgumentException("Documentation link escapes its source: {$path}");
                }
                array_pop($segments);

                continue;
            }
            $segments[] = $segment;
        }

        return implode('/', $segments);
    }
}
