<?php

namespace ApiMedia\Documentation;

use ApiMedia\Documentation\Filament\Pages\Documentation;
use Closure;
use Filament\Contracts\Plugin;
use Filament\Facades\Filament;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Throwable;
use UnitEnum;

final class DocumentationPlugin implements Plugin
{
    /** @var list<string> */
    private array $excluded = [];

    private string|UnitEnum|null $navigationGroup = null;

    private ?Closure $authorization = null;

    public static function make(): self
    {
        return new self;
    }

    public function getId(): string
    {
        return 'documentation';
    }

    /** @param list<string> $ids */
    public function withoutSources(array $ids): self
    {
        $this->excluded = $ids;

        return $this;
    }

    public function navigationGroup(string|UnitEnum|null $group): self
    {
        $this->navigationGroup = $group;

        return $this;
    }

    public function getNavigationGroup(): string|UnitEnum|null
    {
        return $this->navigationGroup;
    }

    /** @param Closure(DocumentationNode): bool $callback */
    public function authorize(Closure $callback): self
    {
        $this->authorization = $callback;

        return $this;
    }

    /** @return array<string, DocumentationSource> */
    public function sources(): array
    {
        $sources = [];
        foreach ($this->unfilteredSources() as $source) {
            $filtered = $this->authorizedSource($source);
            if ($filtered !== null) {
                $sources[$source->id] = $filtered;
            }
        }

        return $sources;
    }

    public function chapter(string $source, string $chapter): ?DocumentationChapter
    {
        $sources = $this->sources();

        return isset($sources[$source]) ? $sources[$source]->chapter($chapter) : null;
    }

    public function hasSource(string $source): bool
    {
        return isset($this->unfilteredSources()[$source]);
    }

    public function hasChapter(string $source, string $chapter): bool
    {
        $sources = $this->unfilteredSources();

        return isset($sources[$source]) && $sources[$source]->chapter($chapter) !== null;
    }

    public function sourceHasChapters(string $source): bool
    {
        $sources = $this->unfilteredSources();

        return isset($sources[$source]) && $sources[$source]->chapters !== [];
    }

    public function canAccessPage(): bool
    {
        try {
            $sources = $this->unfilteredSources();
        } catch (Throwable $exception) {
            if (! app()->isProduction()) {
                throw $exception;
            }
            report($exception);

            // Let the page render the catalog-unavailable state.
            return true;
        }

        $hasChapters = false;
        foreach ($sources as $source) {
            if ($source->chapters === []) {
                continue;
            }

            $hasChapters = true;
            if ($this->authorizedSource($source) !== null) {
                return true;
            }
        }

        return ! $hasChapters;
    }

    public static function url(string $source, string $chapter, ?string $panelId = null): ?string
    {
        $panel = $panelId === null ? Filament::getCurrentPanel() : (Filament::getPanels()[$panelId] ?? null);
        if ($panel === null || ! $panel->hasPlugin('documentation')) {
            return null;
        }
        $user = $panel->auth()->user();
        if ($user === null) {
            return null;
        }

        $canAccessPanel = $user instanceof FilamentUser
            ? $user->canAccessPanel($panel)
            : config('app.env') === 'local';
        if (! $canAccessPanel) {
            return null;
        }
        $plugin = $panel->getPlugin('documentation');
        if (! $plugin instanceof self || $plugin->chapter($source, $chapter) === null) {
            return null;
        }

        return Documentation::chapterUrl($source, $chapter, $panel->getId());
    }

    public function register(Panel $panel): void
    {
        $panel->pages([Documentation::class]);
    }

    public function boot(Panel $panel): void {}

    /** @return array<string, DocumentationSource> */
    private function unfilteredSources(): array
    {
        return app(DocumentationCatalog::class)->sources(app()->getLocale(), $this->excluded);
    }

    private function authorizedSource(DocumentationSource $source): ?DocumentationSource
    {
        if (! $this->allows(new DocumentationNode(DocumentationNodeType::Guide, $source->id))) {
            return null;
        }

        $chapters = [];
        foreach ($source->chapters as $path => $chapter) {
            $allowed = true;
            foreach ($chapter->parentSections as $section) {
                if (! $this->allows(new DocumentationNode(DocumentationNodeType::Section, $source->id, $section))) {
                    $allowed = false;
                    break;
                }
            }
            if ($allowed && $chapter->type !== DocumentationNodeType::Guide) {
                $allowed = $this->allows($chapter->node($source->id));
            }
            if ($allowed) {
                $chapters[$path] = $chapter;
            }
        }

        return $chapters === [] ? null : $source->withChapters($chapters);
    }

    private function allows(DocumentationNode $node): bool
    {
        try {
            return $this->authorization === null || (bool) ($this->authorization)($node);
        } catch (Throwable $exception) {
            if (! app()->isProduction()) {
                throw $exception;
            }
            report($exception);

            return false;
        }
    }
}
