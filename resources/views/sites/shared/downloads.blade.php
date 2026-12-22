<x-site.layout :site="$site" :seo="$seo">
    <x-site.page-header title="Download" :description="__('Formulir, brosur dan dokumen yang dapat diunduh.')" />

    <div class="mx-auto flex max-w-7xl flex-col gap-10 px-4 py-10 sm:px-6 md:py-14 lg:px-10">
        @forelse ($groups as $category => $downloads)
            <section>
                @if ($groups->count() > 1 || $category !== $other)
                    <h2 class="site-section-title mb-5">{{ $category }}</h2>
                @endif
                <ul class="grid gap-4 lg:grid-cols-2">
                    @foreach ($downloads as $download)
                        <li class="site-card flex flex-col gap-4 p-5 sm:flex-row sm:items-center">
                            <span class="flex size-12 shrink-0 items-center justify-center rounded-md bg-surface-low text-brand"><x-site.icon name="description" /></span>
                            <div class="min-w-0 flex-1">
                                <h3 class="font-semibold text-on-surface">{{ $download->title }}</h3>
                                @if ($download->description)
                                    <p class="mt-1 text-sm text-on-surface-variant">{{ $download->description }}</p>
                                @endif
                                <p class="site-meta mt-1 text-xs!">{{ $download->fileLabel() }}</p>
                            </div>
                            <a href="{{ route('site.downloads.file', $download->id) }}" class="site-btn-primary shrink-0" aria-label="{{ __('Unduh :title', ['title' => $download->title]) }}">
                                <x-site.icon name="download" class="text-[18px]!" /> {{ __('Unduh') }}
                            </a>
                        </li>
                    @endforeach
                </ul>
            </section>
        @empty
            <p class="site-card p-10 text-center text-on-surface-variant">{{ __('Belum ada berkas untuk diunduh.') }}</p>
        @endforelse
    </div>
</x-site.layout>
