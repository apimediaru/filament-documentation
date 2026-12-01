<?php

namespace ApiMedia\Documentation\Tests;

use ApiMedia\Documentation\DocumentationCatalog;
use ApiMedia\Documentation\DocumentationNode;
use ApiMedia\Documentation\DocumentationNodeType;
use ApiMedia\Documentation\DocumentationPlugin;
use ApiMedia\Documentation\Filament\Pages\Documentation;
use Filament\Facades\Filament;
use Filament\Panel;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Auth\User;
use Illuminate\Log\Events\MessageLogged;
use InvalidArgumentException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class PageTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir().'/documentation-page-'.bin2hex(random_bytes(8));
        mkdir($this->root.'/docs/ru', 0777, true);
        mkdir($this->root.'/docs/en', 0777, true);
        $this->declareSource('site');
        file_put_contents($this->root.'/docs/ru/01-intro.md', "# Введение\n\nТекст инструкции");
        $this->app->instance(DocumentationCatalog::class, new DocumentationCatalog($this->root, []));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::bootCurrentPanel();
        $this->actingAs(new Reader(['id' => 1, 'name' => 'Reader', 'email' => 'reader@example.test', 'remember_token' => null, 'allowed' => true]));
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->root);
        parent::tearDown();
    }

    private function declareSource(string $id): void
    {
        file_put_contents($this->root.'/composer.json', json_encode(['extra' => ['apimediaru' => ['documentation' => [
            'id' => $id, 'title' => ['ru' => 'Сайт', 'en' => 'Site'], 'path' => 'docs',
        ]]]], JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function opens_first_chapter_and_generates_shareable_links(): void
    {
        $url = DocumentationPlugin::url('site', 'intro');
        $this->assertStringEndsWith('/admin/documentation/site/intro', $url);
        $this->get($url)->assertOk()->assertSee('Текст инструкции');
        $this->get(Documentation::getUrl())->assertRedirect($url);
    }

    #[Test]
    public function redirects_legacy_query_links_to_the_canonical_route(): void
    {
        $canonical = Documentation::chapterUrl('site', 'intro');

        $this->get(Documentation::getUrl().'?source=site&chapter=intro')
            ->assertRedirect($canonical);
    }

    #[Test]
    public function generates_nested_chapter_routes(): void
    {
        mkdir($this->root.'/docs/ru/01-content', 0777, true);
        file_put_contents($this->root.'/docs/ru/01-content/_index.md', '# Контент');
        file_put_contents($this->root.'/docs/ru/01-content/01-page.md', '# Страница');

        $url = DocumentationPlugin::url('site', 'content/page');
        $this->assertStringEndsWith('/admin/documentation/site/content/page', $url);
        $this->get($url)
            ->assertOk()
            ->assertSee('Страница')
            ->assertSee('wire:navigate', false)
            ->assertSee('x-on:click="open = ! open"', false)
            ->assertSee('aria-current="page"', false);
    }

    #[Test]
    public function guide_route_renders_its_optional_overview(): void
    {
        file_put_contents($this->root.'/docs/ru/_index.md', "# Обзор сайта\n\nТекст обзора");

        $url = DocumentationPlugin::url('site', '');
        $this->assertSame(Documentation::chapterUrl('site'), $url);
        $this->get($url)->assertOk()->assertSee('Текст обзора');
    }

    #[Test]
    public function guide_route_redirects_to_the_first_chapter_without_an_overview(): void
    {
        $this->get(Documentation::chapterUrl('site'))
            ->assertRedirect(Documentation::chapterUrl('site', 'intro'));
    }

    public static function scalar_like_slugs(): iterable
    {
        yield ['true'];
        yield ['false'];
        yield ['1e3'];
    }

    #[Test]
    #[DataProvider('scalar_like_slugs')]
    public function generated_links_preserve_scalar_like_source_and_chapter_names(string $slug): void
    {
        $this->declareSource($slug);
        file_put_contents($this->root.'/docs/ru/02-'.$slug.'.md', "# Глава\n\nТекст выбранной главы");

        $url = DocumentationPlugin::url($slug, $slug);
        $this->assertNotNull($url);
        $this->get($url)->assertOk()->assertSee('Текст выбранной главы');
    }

    #[Test]
    public function malformed_chapter_parameter_shows_the_missing_state(): void
    {
        $this->get(Documentation::getUrl().'?chapter%5B0%5D=intro')
            ->assertOk()->assertSee('Глава не найдена')->assertDontSee('Текст инструкции');
    }

    #[Test]
    public function missing_explicit_chapter_does_not_redirect_to_first(): void
    {
        $this->get(Documentation::chapterUrl('site', 'removed'))
            ->assertOk()->assertSee('Глава не найдена')->assertDontSee('Текст инструкции');
        $this->assertNull(DocumentationPlugin::url('site', 'removed'));
    }

    #[Test]
    public function switching_language_keeps_the_chapter_and_uses_fallback(): void
    {
        Livewire::test(Documentation::class, ['source' => 'site', 'chapter' => 'intro'])->assertSet('chapter', 'intro');
        $this->app->setLocale('en');
        Livewire::test(Documentation::class, ['source' => 'site', 'chapter' => 'intro'])->assertSet('chapter', 'intro')
            ->assertSee('An English translation is not available yet.')->assertSee('Текст инструкции');
        file_put_contents($this->root.'/docs/en/01-intro.md', "# Introduction\n\nEnglish instructions");
        Livewire::test(Documentation::class, ['source' => 'site', 'chapter' => 'intro'])
            ->assertSee('English instructions')->assertDontSee('Текст инструкции');
        $this->app->setLocale('ru');
        Livewire::test(Documentation::class, ['source' => 'site', 'chapter' => 'intro'])
            ->assertSee('Текст инструкции')->assertDontSee('English instructions');
    }

    #[Test]
    public function excluded_guide_disappears_from_menu_and_links(): void
    {
        Filament::getCurrentPanel()->getPlugin('documentation')->withoutSources(['site']);
        Livewire::test(Documentation::class)->assertSee('Руководства пока не добавлены.');
        $this->assertNull(DocumentationPlugin::url('site', 'intro'));
    }

    #[Test]
    public function package_update_is_visible_without_a_persistent_copy(): void
    {
        $component = Livewire::test(Documentation::class, ['source' => 'site', 'chapter' => 'intro']);
        file_put_contents($this->root.'/docs/ru/01-intro.md', "# Введение\n\nОбновлённая инструкция");
        $component->call('$refresh')->assertSee('Обновлённая инструкция')->assertDontSee('Текст инструкции');
        unlink($this->root.'/docs/ru/01-intro.md');
        $component->call('$refresh')->assertSee('Глава не найдена');
        $this->assertNull(DocumentationPlugin::url('site', 'intro'));
    }

    #[Test]
    public function links_are_hidden_when_panel_has_no_plugin_or_user(): void
    {
        Filament::setCurrentPanel(null);
        $this->assertNull(DocumentationPlugin::url('site', 'intro'));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::auth()->logout();
        $this->assertNull(DocumentationPlugin::url('site', 'intro'));
        $this->get(Documentation::getUrl())->assertRedirect();
    }

    #[Test]
    public function panel_authorization_applies_to_routes_and_links(): void
    {
        $this->get(Documentation::chapterUrl('site', 'intro'))->assertOk()->assertSee('Текст инструкции');
        $this->actingAs(new Reader(['id' => 2, 'name' => 'Denied', 'allowed' => false]));
        $this->assertNull(DocumentationPlugin::url('site', 'intro'));
        $this->get(Documentation::chapterUrl('site', 'intro'))->assertForbidden();
    }

    #[Test]
    public function plugin_authorization_hides_denied_chapters_and_forbids_direct_access(): void
    {
        $plugin = Filament::getCurrentPanel()->getPlugin('documentation');
        assert($plugin instanceof DocumentationPlugin);
        $plugin->authorize(static fn (DocumentationNode $node): bool => $node->type !== DocumentationNodeType::Chapter);

        $this->assertFalse(Documentation::canAccess());
        $this->assertNull(DocumentationPlugin::url('site', 'intro'));
        $this->get(Documentation::chapterUrl('site', 'intro'))->assertForbidden();
    }

    #[Test]
    public function authorization_callback_receives_the_public_node_identity(): void
    {
        $seen = [];
        $plugin = Filament::getCurrentPanel()->getPlugin('documentation');
        assert($plugin instanceof DocumentationPlugin);
        $plugin->authorize(static function (DocumentationNode $node) use (&$seen): bool {
            $seen[] = $node;

            return true;
        });

        $plugin->sources();

        $this->assertEquals([
            new DocumentationNode(DocumentationNodeType::Guide, 'site'),
            new DocumentationNode(DocumentationNodeType::Chapter, 'site', 'intro'),
        ], $seen);
    }

    #[Test]
    public function section_authorization_is_inherited_by_its_descendants(): void
    {
        $this->addNestedPage();
        $plugin = Filament::getCurrentPanel()->getPlugin('documentation');
        assert($plugin instanceof DocumentationPlugin);
        $plugin->authorize(static fn (DocumentationNode $node): bool => ! (
            $node->type === DocumentationNodeType::Section && $node->path === 'content'
        ));

        $this->assertArrayHasKey('intro', $plugin->sources()['site']->chapters);
        $this->assertArrayNotHasKey('content', $plugin->sources()['site']->chapters);
        $this->assertArrayNotHasKey('content/page', $plugin->sources()['site']->chapters);
        $this->get(Documentation::chapterUrl('site', 'content/page'))->assertForbidden();
    }

    #[Test]
    public function rendering_internal_links_authorizes_the_guide_once(): void
    {
        file_put_contents($this->root.'/docs/ru/01-intro.md', "# Intro\n\n[Intro](01-intro.md) and [Setup](02-setup.md#steps)");
        file_put_contents($this->root.'/docs/ru/02-setup.md', "# Setup\n\n## Steps {#steps}");

        $guideChecks = 0;
        $plugin = Filament::getCurrentPanel()->getPlugin('documentation');
        assert($plugin instanceof DocumentationPlugin);
        $plugin->authorize(static function (DocumentationNode $node) use (&$guideChecks): bool {
            if ($node->type === DocumentationNodeType::Guide) {
                $guideChecks++;
            }

            return true;
        });

        $page = new Documentation;
        $page->source = 'site';
        $page->chapter = 'intro';
        $html = $page->render()->getData()['html'];

        $this->assertStringContainsString('href="'.Documentation::chapterUrl('site', 'intro').'"', $html);
        $this->assertStringContainsString('href="'.Documentation::chapterUrl('site', 'setup').'#steps"', $html);
        $this->assertSame(1, $guideChecks);
    }

    #[Test]
    public function link_to_a_denied_chapter_is_rendered_as_plain_text(): void
    {
        file_put_contents($this->root.'/docs/ru/01-intro.md', "# Введение\n\n[Закрытая глава](02-secret.md#details)");
        file_put_contents($this->root.'/docs/ru/02-secret.md', "# Секрет\n\n## Подробности {#details}");
        $plugin = Filament::getCurrentPanel()->getPlugin('documentation');
        assert($plugin instanceof DocumentationPlugin);
        $plugin->authorize(static fn (DocumentationNode $node): bool => $node->path !== 'secret' || Filament::auth()->id() === 1);

        $intro = Documentation::chapterUrl('site', 'intro');
        $secret = Documentation::chapterUrl('site', 'secret');
        $this->get($intro)->assertOk()->assertSee('href="'.$secret.'#details"', false);

        $this->actingAs(new Reader(['id' => 2, 'name' => 'Reader', 'allowed' => true]));
        $this->get($intro)->assertOk()->assertSee('Закрытая глава')->assertDontSee($secret, false);
        $this->assertNull(DocumentationPlugin::url('site', 'secret'));
        $this->get($secret)->assertForbidden();
    }

    #[Test]
    public function plugin_configures_the_filament_navigation_group(): void
    {
        $plugin = Filament::getCurrentPanel()->getPlugin('documentation');
        assert($plugin instanceof DocumentationPlugin);
        $plugin->navigationGroup('Управление');

        $this->assertSame('Управление', Documentation::getNavigationGroup());

        $plugin->navigationGroup(DocumentationNodeType::Guide);
        $this->assertSame(DocumentationNodeType::Guide, Documentation::getNavigationGroup());

        $plugin->navigationGroup(null);
        $this->assertNull(Documentation::getNavigationGroup());
    }

    #[Test]
    public function empty_catalog_shows_the_empty_state(): void
    {
        unlink($this->root.'/docs/ru/01-intro.md');

        $this->assertTrue(Documentation::canAccess());
        $this->get(Documentation::getUrl())->assertOk()->assertSee('Руководства пока не добавлены.');
    }

    #[Test]
    public function production_denies_access_when_the_authorization_callback_throws(): void
    {
        $this->app->detectEnvironment(static fn (): string => 'production');
        $plugin = Filament::getCurrentPanel()->getPlugin('documentation');
        assert($plugin instanceof DocumentationPlugin);
        $plugin->authorize(static fn (DocumentationNode $node): bool => throw new InvalidArgumentException('Cannot evaluate access'));

        $this->assertFalse(Documentation::canAccess());
        $this->assertNull(DocumentationPlugin::url('site', 'intro'));
        $this->get(Documentation::chapterUrl('site', 'intro'))
            ->assertForbidden()
            ->assertDontSee('Текст инструкции')
            ->assertDontSee('Cannot evaluate access');
    }

    #[Test]
    public function production_keeps_a_chapter_authorization_failure_as_forbidden(): void
    {
        file_put_contents($this->root.'/docs/ru/02-public.md', '# Открытая глава');
        $plugin = Filament::getCurrentPanel()->getPlugin('documentation');
        assert($plugin instanceof DocumentationPlugin);
        $plugin->authorize(static fn (DocumentationNode $node): bool => $node->path !== 'intro');
        config(['app.env' => 'production']);
        $this->app->detectEnvironment(static fn (): string => 'production');

        $this->get(Documentation::chapterUrl('site', 'intro'))->assertForbidden();
    }

    #[Test]
    public function production_hides_catalog_errors_from_the_reader(): void
    {
        $messages = [];
        $this->app['events']->listen(MessageLogged::class, static function (MessageLogged $event) use (&$messages): void {
            $messages[] = $event->message;
        });
        mkdir($this->root.'/docs/ru/01-broken', 0777, true);
        file_put_contents($this->root.'/docs/ru/01-broken/01-page.md', '# Страница');
        $this->app->detectEnvironment(static fn (): string => 'production');

        $response = $this->get(Documentation::getUrl())
            ->assertOk()
            ->assertSee('Документация временно недоступна.');
        $response->assertDontSee($this->root);
        $this->assertStringContainsString('Missing documentation section index', implode("\n", $messages));
    }

    #[Test]
    public function documentation_check_command_validates_the_catalog(): void
    {
        $this->artisan('documentation:check')->assertSuccessful();
    }

    #[Test]
    public function documentation_check_command_fails_for_an_invalid_catalog(): void
    {
        mkdir($this->root.'/docs/ru/01-broken', 0777, true);
        file_put_contents($this->root.'/docs/ru/01-broken/01-page.md', '# Страница');

        $this->artisan('documentation:check')
            ->expectsOutputToContain('Missing documentation section index')
            ->assertFailed();
    }

    #[Test]
    public function links_follow_filaments_local_exception_for_users_without_the_panel_contract(): void
    {
        $this->actingAs((new User)->forceFill(['id' => 3, 'name' => 'Reader']));
        $url = Documentation::chapterUrl('site', 'intro');

        config(['app.env' => 'local']);
        $this->assertSame($url, DocumentationPlugin::url('site', 'intro', 'admin'));
        $this->get($url)->assertOk();

        config(['app.env' => 'production']);
        $this->get($url)->assertForbidden();
        $this->assertNull(DocumentationPlugin::url('site', 'intro', 'admin'));
    }

    #[Test]
    public function another_panel_does_not_inherit_the_documentation_plugin(): void
    {
        Filament::registerPanel(Panel::make()->id('other')->path('other'));
        $this->assertNull(DocumentationPlugin::url('site', 'intro', 'other'));
        $this->assertNull(DocumentationPlugin::url('site', 'intro', 'unknown'));
        $this->assertNotNull(DocumentationPlugin::url('site', 'intro', 'admin'));
    }

    private function addNestedPage(): void
    {
        mkdir($this->root.'/docs/ru/01-content', 0777, true);
        file_put_contents($this->root.'/docs/ru/01-content/_index.md', '# Контент');
        file_put_contents($this->root.'/docs/ru/01-content/01-page.md', '# Страница');
    }
}
