@foreach ($items as $item)
    @php
        $entry = $item->chapter;
        $isCurrent = $currentChapter === $entry->slug;
        $isActiveBranch = $entry->type === \ApiMedia\Documentation\DocumentationNodeType::Section
            && ($isCurrent || str_starts_with(($currentChapter ?? '').'/', $entry->slug.'/'));
    @endphp
    <li x-data="{ open: @js($isActiveBranch) }">
        <div class="documentation-nav-item" style="padding-inline-start: {{ $depth * 0.75 }}rem">
            @if ($item->children !== [])
                <button type="button"
                        x-on:click="open = ! open"
                        x-bind:aria-expanded="open"
                        aria-label="{{ __('documentation::documentation.toggle_section', ['section' => $entry->title]) }}">
                    <x-filament::icon icon="heroicon-m-chevron-right"
                        class="documentation-nav-chevron"
                        x-bind:class="{ 'documentation-nav-chevron-open': open }" />
                </button>
            @endif
            <a wire:navigate
               href="{{ \ApiMedia\Documentation\Filament\Pages\Documentation::chapterUrl($guide->id, $entry->slug) }}"
               @if ($isCurrent) aria-current="page" @endif>
                {{ $entry->title }}
            </a>
        </div>
        @if ($item->children !== [])
            <ul x-show="open" x-cloak>
                @include('documentation::navigation-items', [
                    'items' => $item->children,
                    'guide' => $guide,
                    'currentChapter' => $currentChapter,
                    'depth' => $depth + 1,
                ])
            </ul>
        @endif
    </li>
@endforeach
