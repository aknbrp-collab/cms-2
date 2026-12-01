@php($categoryUrl = route('site.articles.category', $article->category))

<x-site.layout :site="$site" :seo="$seo">
    <div class="mx-auto max-w-7xl px-4 py-8 sm:px-6 md:py-12 lg:px-10">
        {{-- Back link and breadcrumb. --}}
        <nav aria-label="Breadcrumb" class="mb-6 flex flex-wrap items-center gap-1.5 text-xs font-bold text-on-surface-variant">
            <a href="{{ $categoryUrl }}" class="me-3 inline-flex items-center gap-1 text-brand hover:underline">
                <x-site.icon name="arrow_back" class="text-[16px]!" /> {{ $article->category->label() }}
            </a>
            <a href="{{ route('site.home') }}" class="hover:text-brand">{{ __('Beranda') }}</a>
            <span aria-hidden="true">/</span>
            <a href="{{ route('site.articles.index') }}" class="hover:text-brand">{{ __('Artikel') }}</a>
            <span aria-hidden="true">/</span>
            <a href="{{ $categoryUrl }}" class="hover:text-brand">{{ $article->category->label() }}</a>
        </nav>

        <div class="grid items-start gap-8 lg:grid-cols-12">
            <article class="site-card site-accent-top overflow-hidden lg:col-span-8">
                <header class="flex flex-col gap-4 p-6 md:p-10 md:pb-6">
                    <div class="flex flex-wrap items-center gap-3">
                        <a href="{{ $categoryUrl }}" class="site-chip">{{ $article->category->label() }}</a>
                        <span class="site-meta inline-flex items-center gap-1.5">
                            <x-site.icon name="calendar_today" class="text-[15px]!" />
                            <time datetime="{{ $article->published_at?->toIso8601String() }}">{{ $article->published_at?->translatedFormat('l, d F Y') }}</time>
                        </span>
                    </div>
                    <h1 class="site-heading text-balance md:text-[40px]! md:leading-[48px]!">{{ $article->title }}</h1>
                    <div class="flex items-center gap-3 border-t border-border-subtle pt-4">
                        <span class="flex size-10 items-center justify-center rounded-full bg-surface-low text-brand"><x-site.icon name="person" /></span>
                        <span class="text-sm font-bold text-on-surface">{{ $article->authors }}</span>
                    </div>
                </header>

                @if ($article->image)
                    <figure class="px-6 md:px-10">
                        <x-site.image :asset="$article->image" :alt="$article->image_caption ?: $article->title" class="aspect-[16/9] w-full rounded-md" />
                        @if ($article->image_caption)
                            <figcaption class="mt-2 text-sm text-muted italic">{{ $article->image_caption }}</figcaption>
                        @endif
                    </figure>
                @endif

                <div class="p-6 md:p-10">
                    @if ($article->abstract)
                        <p class="mb-6 text-lg leading-relaxed font-medium whitespace-pre-line text-on-surface">{{ $article->abstract }}</p>
                    @endif

                    {{-- Sanitised by App\Support\RichText when received. --}}
                    <div class="prose-site">{!! $article->body !!}</div>

                    @if ($article->keywords)
                        <p class="mt-8 text-sm"><span class="font-semibold text-on-surface">{{ __('Kata kunci:') }}</span> <span class="text-on-surface-variant">{{ $article->keywords }}</span></p>
                    @endif

                    <div class="mt-10 flex flex-wrap items-center gap-2 border-t border-border-subtle pt-6 text-sm">
                        <span class="font-semibold text-on-surface">{{ __('Bagikan:') }}</span>
                        <a class="rounded-full border border-border-subtle px-3.5 py-1.5 font-semibold text-brand transition-colors hover:border-brand hover:bg-surface-low" target="_blank" rel="noopener" href="https://wa.me/?text={{ urlencode($article->title.' '.url()->current()) }}">WhatsApp</a>
                        <a class="rounded-full border border-border-subtle px-3.5 py-1.5 font-semibold text-brand transition-colors hover:border-brand hover:bg-surface-low" target="_blank" rel="noopener" href="https://www.facebook.com/sharer/sharer.php?u={{ urlencode(url()->current()) }}">Facebook</a>
                        <a class="rounded-full border border-border-subtle px-3.5 py-1.5 font-semibold text-brand transition-colors hover:border-brand hover:bg-surface-low" target="_blank" rel="noopener" href="https://x.com/intent/post?url={{ urlencode(url()->current()) }}&text={{ urlencode($article->title) }}">X</a>
                    </div>
                </div>
            </article>

            <aside class="flex flex-col gap-6 lg:sticky lg:top-28 lg:col-span-4">
                @if ($related->isNotEmpty())
                    <section class="site-card p-6">
                        <h2 class="site-section-title mb-4">{{ __('Artikel :category lainnya', ['category' => $article->category->label()]) }}</h2>
                        <ul class="flex flex-col divide-y divide-border-subtle">
                            @foreach ($related as $item)
                                <li>
                                    <a href="{{ route('site.articles.show', [$item->category, $item->slug]) }}" class="group flex gap-4 py-4 first:pt-0 last:pb-0">
                                        <x-site.image :asset="$item->image" conversion="thumb" :alt="$item->title" class="size-20 shrink-0 rounded-md" />
                                        <span class="flex min-w-0 flex-col gap-1">
                                            <time datetime="{{ $item->published_at?->toDateString() }}" class="site-meta text-xs!">{{ $item->published_at?->translatedFormat('d M Y') }}</time>
                                            <span class="line-clamp-3 text-sm leading-snug font-bold text-on-surface group-hover:text-brand">{{ $item->title }}</span>
                                        </span>
                                    </a>
                                </li>
                            @endforeach
                        </ul>
                    </section>
                @endif

                <a href="{{ $categoryUrl }}" class="site-link">{{ __('Semua artikel :category', ['category' => $article->category->label()]) }} <x-site.icon name="arrow_forward" class="text-[18px]!" /></a>
            </aside>
        </div>
    </div>
</x-site.layout>
