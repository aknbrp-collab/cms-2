@props(['article', 'showCategory' => true])

{{-- Teaser of a SIAKAD article (Artikel section). --}}
@php($url = route('site.articles.show', [$article->category, $article->slug]))

<article class="group site-card site-card-hover flex h-full flex-col overflow-hidden">
    <a href="{{ $url }}" tabindex="-1" class="relative block aspect-[16/10] shrink-0 overflow-hidden bg-surface-container">
        <x-site.image :asset="$article->image" conversion="thumb" :alt="$article->image_caption ?: $article->title" class="h-full w-full transition duration-300 group-hover:scale-[1.03]" />
        @if ($showCategory)
            <span class="site-chip absolute start-3 top-3 shadow-sm">{{ $article->category->label() }}</span>
        @endif
    </a>

    <div class="flex flex-1 flex-col gap-2 p-6">
        <time datetime="{{ $article->published_at?->toDateString() }}" class="site-meta">{{ $article->published_at?->translatedFormat('d F Y') }}</time>
        <h3 class="site-title transition-colors group-hover:text-brand">
            <a href="{{ $url }}">{{ $article->title }}</a>
        </h3>
        <p class="text-sm font-bold text-brand">{{ $article->authors }}</p>
        @if ($article->abstract)
            <p class="line-clamp-3 text-sm leading-[22px] text-on-surface-variant">{{ $article->abstract }}</p>
        @endif
        <span class="site-link mt-auto pt-2">
            {{ __('Baca selengkapnya') }} <x-site.icon name="arrow_forward" class="text-[16px]! transition group-hover:translate-x-1" />
        </span>
    </div>
</article>
