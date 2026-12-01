<?php

namespace ApiMedia\Documentation\Tests;

use ApiMedia\Documentation\DocumentationCatalog;
use Illuminate\Filesystem\Filesystem;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;

class CatalogTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir().'/documentation-'.bin2hex(random_bytes(8));
        mkdir($this->root.'/docs/ru', 0777, true);
        mkdir($this->root.'/docs/en', 0777, true);
        file_put_contents($this->root.'/composer.json', json_encode(['extra' => ['apimediaru' => ['documentation' => [
            'id' => 'site', 'title' => ['ru' => 'Сайт', 'en' => 'Site'], 'path' => 'docs',
        ]]]], JSON_THROW_ON_ERROR));
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->root);
        parent::tearDown();
    }

    private function catalog(): DocumentationCatalog
    {
        return new DocumentationCatalog($this->root, []);
    }

    #[Test]
    public function reads_translations_and_fallback_with_stable_addresses(): void
    {
        file_put_contents($this->root.'/docs/ru/02-library.md', "# Библиотека\n\nТекст");
        $chapter = $this->catalog()->chapter('site', 'library', 'en');
        $this->assertSame('Библиотека', $chapter->title);
        $this->assertTrue($chapter->fallback);
        rename($this->root.'/docs/ru/02-library.md', $this->root.'/docs/ru/12-library.md');
        file_put_contents($this->root.'/docs/en/12-library.md', "# Library\n\nEnglish");
        $chapter = $this->catalog()->chapter('site', 'library', 'en');
        $this->assertSame('Library', $chapter->title);
        $this->assertFalse($chapter->fallback);
    }

    #[Test]
    public function removal_and_exclusion_use_the_same_catalog(): void
    {
        $path = $this->root.'/docs/ru/01-library.md';
        file_put_contents($path, '# Библиотека');
        $this->assertNotNull($this->catalog()->chapter('site', 'library', 'ru'));
        $this->assertNull($this->catalog()->chapter('site', 'library', 'ru', ['site']));
        unlink($path);
        $this->assertNull($this->catalog()->chapter('site', 'library', 'ru'));
        $this->assertNull($this->catalog()->chapter('site', '../../composer', 'ru'));
    }

    #[Test]
    public function sorts_numeric_prefixes_and_sanitizes_markdown(): void
    {
        file_put_contents($this->root.'/docs/ru/10-last.md', '# Last');
        file_put_contents($this->root.'/docs/ru/2-first.md', "# First\n\n<img src=x onerror=alert(1)>\n\n<script>alert(2)</script>");
        $source = $this->catalog()->sources('ru')['site'];
        $this->assertSame(['first', 'last'], array_keys($source->chapters));
        $html = $source->chapters['first']->html();
        $this->assertStringNotContainsString('onerror', $html);
        $this->assertStringNotContainsString('<script>alert', $html);
    }

    #[Test]
    public function rejects_duplicate_chapters_in_a_language(): void
    {
        file_put_contents($this->root.'/docs/ru/01-library.md', '# One');
        file_put_contents($this->root.'/docs/ru/02-library.md', '# Two');
        $this->expectException(InvalidArgumentException::class);
        $this->catalog()->sources('ru');
    }

    #[Test]
    public function supports_cyrillic_filenames_like_the_original_viewer(): void
    {
        file_put_contents($this->root.'/docs/ru/03-Работа_с_блоками.md', '# Работа с блоками');
        $chapter = $this->catalog()->chapter('site', 'rabota-s-blokami', 'ru');
        $this->assertSame('Работа с блоками', $chapter->title);
    }

    #[Test]
    public function reads_nested_sections_and_rewrites_markdown_links(): void
    {
        mkdir($this->root.'/docs/ru/01-content', 0777, true);
        file_put_contents($this->root.'/docs/ru/01-content/_index.md', '# Контент');
        file_put_contents($this->root.'/docs/ru/01-content/01-page.md', "# Страница\n\n## Настройки {#settings}");
        file_put_contents($this->root.'/docs/ru/01-intro.md', "# Введение\n\n[Настройки](01-content/01-page.md#settings)");

        $source = $this->catalog()->sources('ru')['site'];
        $this->assertSame(['content', 'content/page', 'intro'], array_keys($source->chapters));
        $html = $source->chapters['intro']->html(static fn (string $path): string => '/admin/documentation/site/'.$path);
        $this->assertStringContainsString('href="/admin/documentation/site/content/page#settings"', $html);
        $this->assertStringContainsString('class="documentation-internal-link"', $html);
        $this->assertStringContainsString('id="settings"', $source->chapters['content/page']->html());
    }

    #[Test]
    public function only_commonmark_links_are_validated_and_rewritten(): void
    {
        file_put_contents($this->root.'/docs/ru/01-intro.md', <<<'MD'
            # Intro

            ```markdown
            [missing](missing-fenced.md) [example](02-page.md)
            ```

            `[missing](missing-inline.md) [example](02-page.md)`

            \[missing](missing-escaped.md) \[example](02-page.md)

            ![Example [missing](missing-alt.md)](example.png)

            [Page](02-page.md)
            MD);
        file_put_contents($this->root.'/docs/ru/02-page.md', '# Page');

        $chapter = $this->catalog()->chapter('site', 'intro', 'ru');
        $html = $chapter->html(static fn (string $path): string => '/panel/'.$path);

        $this->assertSame(3, substr_count($html, '[example](02-page.md)'));
        $this->assertSame(1, substr_count($html, 'href="/panel/page"'));
    }

    #[Test]
    public function resolves_reference_and_inline_destinations_with_spaces_and_parentheses(): void
    {
        file_put_contents($this->root.'/docs/ru/01-intro.md', <<<'MD'
            # Intro

            [*inline*](02-a(b)%20c.md#part "Title") and [reference][chapter].

            [chapter]: <02-a(b) c.md#part>
            MD);
        file_put_contents($this->root.'/docs/ru/02-a(b) c.md', "# Chapter\n\n## Part {#part}");

        $chapter = $this->catalog()->chapter('site', 'intro', 'ru');
        $html = $chapter->html(static fn (string $path): string => '/panel/'.$path);

        $this->assertSame(2, substr_count($html, 'href="/panel/ab-c#part"'));
        $this->assertStringContainsString('title="Title"', $html);
        $denied = $chapter->html(static fn (): ?string => null);
        $this->assertStringNotContainsString('href=', $denied);
        $this->assertStringContainsString('<em>inline</em> and reference.', $denied);
    }

    #[Test]
    public function builds_navigation_for_sections_at_any_depth_and_a_guide_overview(): void
    {
        file_put_contents($this->root.'/docs/ru/_index.md', '# Обзор сайта');
        mkdir($this->root.'/docs/ru/01-content/01-pages', 0777, true);
        file_put_contents($this->root.'/docs/ru/01-content/_index.md', '# Контент');
        file_put_contents($this->root.'/docs/ru/01-content/01-pages/_index.md', '# Страницы');
        file_put_contents($this->root.'/docs/ru/01-content/01-pages/01-create.md', '# Создание страницы');

        $source = $this->catalog()->sources('ru')['site'];

        $this->assertSame(['', 'content', 'content/pages', 'content/pages/create'], array_keys($source->chapters));
        $this->assertSame('Обзор сайта', $source->firstChapter()->title);
        $this->assertSame($source->firstChapter(), $source->navigation[0]->chapter);
        $content = $source->navigation[1];
        $this->assertSame('Контент', $content->chapter->title);
        $pages = $content->children[0];
        $this->assertSame('Страницы', $pages->chapter->title);
        $create = $pages->children[0];
        $this->assertSame('Создание страницы', $create->chapter->title);
        $this->assertSame([], $create->children);
    }

    #[Test]
    public function english_section_can_use_russian_index_fallback(): void
    {
        mkdir($this->root.'/docs/ru/01-content', 0777, true);
        mkdir($this->root.'/docs/en/01-content', 0777, true);
        file_put_contents($this->root.'/docs/ru/01-content/_index.md', '# Контент');
        file_put_contents($this->root.'/docs/ru/01-content/01-page.md', '# Страница');
        file_put_contents($this->root.'/docs/en/01-content/01-page.md', '# Page');

        $source = $this->catalog()->sources('en')['site'];

        $this->assertTrue($source->chapters['content']->fallback);
        $this->assertSame('Контент', $source->chapters['content']->title);
        $this->assertFalse($source->chapters['content/page']->fallback);
        $this->assertSame('Page', $source->chapters['content/page']->title);
    }

    #[Test]
    public function changing_a_section_order_prefix_preserves_nested_paths(): void
    {
        mkdir($this->root.'/docs/ru/01-content', 0777, true);
        file_put_contents($this->root.'/docs/ru/01-content/_index.md', '# Контент');
        file_put_contents($this->root.'/docs/ru/01-content/01-page.md', '# Страница');
        $this->assertNotNull($this->catalog()->chapter('site', 'content/page', 'ru'));

        rename($this->root.'/docs/ru/01-content', $this->root.'/docs/ru/09-content');

        $this->assertNotNull($this->catalog()->chapter('site', 'content/page', 'ru'));
    }

    #[Test]
    public function rejects_chapter_symlinks_outside_the_guide(): void
    {
        file_put_contents($this->root.'/secret.md', '# Secret');
        symlink($this->root.'/secret.md', $this->root.'/docs/ru/01-secret.md');
        $this->expectException(InvalidArgumentException::class);
        $this->catalog()->sources('ru');
    }

    #[Test]
    public function discovers_two_packages_and_keeps_site_first(): void
    {
        $packages = [];
        foreach (['second' => 'Бета', 'first' => 'Альфа'] as $id => $title) {
            $path = $this->root.'/'.$id;
            mkdir($path.'/docs/ru', 0777, true);
            file_put_contents($path.'/composer.json', json_encode(['extra' => ['apimediaru' => ['documentation' => [
                'id' => $id, 'title' => ['ru' => $title], 'path' => 'docs',
            ]]]], JSON_THROW_ON_ERROR));
            file_put_contents($path.'/docs/ru/01-library.md', '# '.$title);
            $packages[$id] = $path;
        }
        $catalog = new DocumentationCatalog($this->root, $packages);
        $this->assertSame(['site', 'first', 'second'], array_keys($catalog->sources('ru')));
        $this->assertSame('Альфа', $catalog->chapter('first', 'library', 'ru')->title);
        $this->assertSame('Бета', $catalog->chapter('second', 'library', 'ru')->title);
    }
}
