<x-site.layout :site="$site" :seo="$seo">
    <x-site.page-header
        :title="$category?->label() ?? __('Artikel')"
        :description="__('Tulisan mahasantri dan muhadhir: kajian hadits, kajian umum, dan mozaik.')"
        :crumbs="$category ? [__('Artikel') => route('site.articles.index')] : []"
    />

    <div class="mx-auto flex max-w-7xl flex-col gap-10 px-4 py-10 sm:px-6 md:py-14 lg:px-10">
        {{-- Categories. --}}
        <nav aria-label="{{ __('Kategori artikel') }}" class="flex flex-wrap gap-2">
            @foreach ([null, ...$categories] as $item)
                @php($active = $item === $category)
                <a
                    href="{{ $item ? route('site.articles.category', $item) : route('site.articles.index') }}"
                    @if ($active) aria-current="page" @endif
                    @class([
                        'rounded-full border px-4 py-2 text-sm font-semibold transition-colors',
                        'border-brand bg-primary text-on-primary' => $active,
                        'border-border-subtle text-brand hover:border-brand hover:bg-surface-low' => ! $active,
                    ])
                >{{ $item?->label() ?? __('Semua') }}</a>
            @endforeach
        </nav>

        @if ($articles->isEmpty())
            <p class="site-card p-10 text-center text-on-surface-variant">{{ __('Belum ada artikel.') }}</p>
        @else
            <div class="grid items-stretch gap-6 sm:grid-cols-2 lg:grid-cols-3">
                @foreach ($articles as $article)
                    <x-site.article-card :article="$article" :show-category="$category === null" />
                @endforeach
            </div>

            <div>{{ $articles->links() }}</div>
        @endif
    </div>
</x-site.layout>
