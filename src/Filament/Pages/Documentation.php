<?php

namespace ApiMedia\Documentation\Filament\Pages;

use ApiMedia\Documentation\DocumentationPlugin;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Pages\PageConfiguration;
use Filament\Panel;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Route;
use Livewire\Attributes\Locked;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;
use UnitEnum;

class Documentation extends Page
{
    protected string $view = 'documentation::documentation';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedBookOpen;

    #[Locked]
    public ?string $source = null;

    #[Locked]
    public ?string $chapter = null;

    #[Locked]
    public bool $catalogError = false;

    public static function routes(Panel $panel, ?PageConfiguration $configuration = null): void
    {
        $middleware = static::getRouteMiddleware($panel);
        if ($configuration) {
            $middleware = [...Arr::wrap($middleware), "page-configuration:{$configuration->getKey()}"];
        }

        Route::get(static::getRoutePath($panel).'/{source?}/{chapter?}', static::class)
            ->middleware($middleware)
            ->withoutMiddleware(static::getWithoutRouteMiddleware($panel))
            ->where([
                'source' => '[a-z0-9]+(?:-[a-z0-9]+)*',
                'chapter' => '.*',
            ])
            ->name(static::getRelativeRouteName($panel));
    }

    public static function getNavigationLabel(): string
    {
        return __('documentation::documentation.title');
    }

    public function getTitle(): string
    {
        return static::getNavigationLabel();
    }

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return self::registeredPlugin()?->getNavigationGroup();
    }

    public static function canAccess(): bool
    {
        return self::registeredPlugin()?->canAccessPage() ?? false;
    }

    public static function chapterUrl(string $source, string $chapter = '', ?string $panelId = null): string
    {
        $parameters = ['source' => $source];
        if ($chapter !== '') {
            $parameters['chapter'] = $chapter;
        }

        return static::getUrl($parameters, panel: $panelId);
    }

    public function mount(?string $source = null, ?string $chapter = null): void
    {
        $query = request()->query();
        if (array_key_exists('source', $query) || array_key_exists('chapter', $query)) {
            $querySource = $query['source'] ?? null;
            $queryChapter = $query['chapter'] ?? null;
            if (is_string($querySource) && ($queryChapter === null || is_string($queryChapter))) {
                $this->redirect(static::chapterUrl($querySource, $queryChapter ?? ''), navigate: true);

                return;
            }
            $this->source = '';
            $this->chapter = '';

            return;
        }

        try {
            $plugin = $this->plugin();
            $sources = $plugin->sources();
            if ($source === null) {
                foreach ($sources as $availableSource) {
                    $first = $availableSource->firstChapter();
                    if ($first !== null) {
                        $this->redirect(static::chapterUrl($availableSource->id, $first->slug), navigate: true);

                        return;
                    }
                }

                return;
            }

            $this->source = $source;
            if (! $plugin->hasSource($source)) {
                $this->chapter = $chapter ?? '';

                return;
            }

            $availableSource = $sources[$source] ?? null;
            if ($availableSource === null) {
                abort_if($plugin->sourceHasChapters($source), 403);
                $this->chapter = $chapter ?? '';

                return;
            }

            if ($chapter === null) {
                if ($availableSource->chapter('') !== null) {
                    $this->chapter = '';

                    return;
                }
                $first = $availableSource->firstChapter();
                if ($first !== null) {
                    $this->redirect(static::chapterUrl($source, $first->slug), navigate: true);
                }

                return;
            }

            $this->chapter = $chapter;
            if ($availableSource->chapter($chapter) === null && $plugin->hasChapter($source, $chapter)) {
                abort(403);
            }
        } catch (Throwable $exception) {
            $this->handleCatalogError($exception);
        }
    }

    protected function getViewData(): array
    {
        if ($this->catalogError) {
            return ['sources' => [], 'current' => null, 'html' => null, 'catalogError' => true];
        }

        try {
            $sources = $this->plugin()->sources();
            $source = $sources[$this->source] ?? null;
            $chapter = $this->chapter === null ? null : $source?->chapter($this->chapter);
            $html = $chapter?->html(static fn (string $path): ?string => $source->chapter($path) === null
                ? null
                : static::chapterUrl($source->id, $path));

            return ['sources' => $sources, 'current' => $chapter, 'html' => $html, 'catalogError' => false];
        } catch (Throwable $exception) {
            $this->handleCatalogError($exception);

            return ['sources' => [], 'current' => null, 'html' => null, 'catalogError' => true];
        }
    }

    private function plugin(): DocumentationPlugin
    {
        $plugin = Filament::getCurrentPanel()->getPlugin('documentation');
        assert($plugin instanceof DocumentationPlugin);

        return $plugin;
    }

    private static function registeredPlugin(): ?DocumentationPlugin
    {
        $panel = Filament::getCurrentPanel();
        if ($panel === null || ! $panel->hasPlugin('documentation')) {
            return null;
        }
        $plugin = $panel->getPlugin('documentation');

        return $plugin instanceof DocumentationPlugin ? $plugin : null;
    }

    private function handleCatalogError(Throwable $exception): void
    {
        if ($exception instanceof HttpExceptionInterface) {
            throw $exception;
        }
        if (! app()->isProduction()) {
            throw $exception;
        }
        report($exception);
        $this->catalogError = true;
    }
}
