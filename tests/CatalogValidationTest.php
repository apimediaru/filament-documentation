<?php

namespace ApiMedia\Documentation\Tests;

use ApiMedia\Documentation\DocumentationCatalog;
use Illuminate\Filesystem\Filesystem;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;

class CatalogValidationTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir().'/documentation-validation-'.bin2hex(random_bytes(8));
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

    #[Test]
    public function nested_russian_section_requires_an_index(): void
    {
        $this->write('ru/01-content/01-page.md', '# Страница');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Missing documentation section index');
        $this->catalog()->validate();
    }

    #[Test]
    public function english_node_requires_a_russian_original(): void
    {
        $this->write('en/01-extra.md', '# Extra');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('English documentation has no Russian original');
        $this->catalog()->validate();
    }

    #[Test]
    public function translation_uses_the_same_physical_path_and_order(): void
    {
        $this->write('ru/01-intro.md', '# Введение');
        $this->write('en/02-intro.md', '# Introduction');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Mismatched documentation translations');
        $this->catalog()->validate();
    }

    #[Test]
    public function translation_uses_the_same_explicit_anchors(): void
    {
        $this->write('ru/01-intro.md', "# Введение\n\n## Настройки {#settings}");
        $this->write('en/01-intro.md', "# Introduction\n\n## Settings {#options}");

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Mismatched documentation anchors');
        $this->catalog()->validate();
    }

    #[Test]
    public function relative_markdown_link_must_target_an_existing_file(): void
    {
        $this->write('ru/01-intro.md', "# Введение\n\n[Нет главы](02-missing.md)");

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Missing ru documentation link target');
        $this->catalog()->validate();
    }

    #[Test]
    public function relative_markdown_link_cannot_escape_the_guide(): void
    {
        $this->write('ru/01-intro.md', "# Введение\n\n[Секрет](../../secret.md)");

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Documentation link escapes its source');
        $this->catalog()->validate();
    }

    #[Test]
    public function markdown_fragment_must_target_an_explicit_anchor(): void
    {
        $this->write('ru/01-intro.md', "# Введение\n\n[Настройки](02-page.md#settings)");
        $this->write('ru/02-page.md', "# Страница\n\n## Настройки");

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Missing documentation anchor #settings');
        $this->catalog()->validate();
    }

    private function catalog(): DocumentationCatalog
    {
        return new DocumentationCatalog($this->root, []);
    }

    private function write(string $relativePath, string $contents): void
    {
        $path = $this->root.'/docs/'.$relativePath;
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, $contents);
    }
}
