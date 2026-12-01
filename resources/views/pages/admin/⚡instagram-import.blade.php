<?php

use App\Jobs\ImportInstagramPosts;
use App\Models\Category;
use App\Models\Site;
use App\Services\InstagramImports;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

new #[Title('Import from Instagram')] class extends Component {
    #[Url]
    public string $import = '';

    public string $siteId = '';

    /**
     * One row per post: key, date, caption, photos, videos, imported, include, category.
     *
     * @var list<array{key: string, date: string, caption: string, photos: int, videos: int, imported: bool, include: bool, category: string}>
     */
    public array $rows = [];

    /** @var array<string, string> category id => comma-separated keywords */
    public array $keywords = [];

    /** @var list<string> New category names offered in the lists. */
    public array $newCategories = [];

    public string $newCategory = '';

    public function mount(): void
    {
        $this->authorize('posts.publish');
        $this->authorize('media.create');
        $this->siteId = (string) (current_site()?->id ?? Auth::user()->accessibleSites()->first()?->id);

        if ($this->import !== '' && $this->status === null) {
            $this->import = '';
        }

        $this->loadRows();
    }

    /**
     * @return array<string, mixed>|null
     */
    #[Computed]
    public function status(): ?array
    {
        if (! Str::isUuid($this->import)) {
            return null;
        }

        $status = app(InstagramImports::class)->status($this->import);

        return ($status['user_id'] ?? null) === Auth::id() ? $status : null;
    }

    #[Computed]
    public function site(): ?Site
    {
        return Auth::user()->accessibleSites()->firstWhere('id', $this->siteId);
    }

    /**
     * @return Collection<int, Category>
     */
    #[Computed]
    public function categories(): Collection
    {
        return $this->site
            ? Category::withoutGlobalScopes()->where('site_id', $this->site->id)->orderBy('name')->get()
            : new Collection;
    }

    public function exportUploaded(string $import): void
    {
        $this->import = $import;
        unset($this->status);
        Flux::toast(variant: 'success', text: __('Uploaded. The posts are being unpacked…'));
    }

    public function refreshStatus(): void
    {
        unset($this->status);

        if (($this->status['state'] ?? null) === 'ready' && $this->rows === []) {
            $this->loadRows();
        }
    }

    public function updatedSiteId(): void
    {
        unset($this->site, $this->categories);
        $this->newCategories = [];
        $this->loadRows();
    }

    public function addCategory(): void
    {
        $this->validate(['newCategory' => ['required', 'string', 'max:100']], [], ['newCategory' => __('category name')]);
        $name = Str::squish($this->newCategory);

        if (! in_array($name, $this->newCategories, true) && ! $this->categories->contains(fn (Category $category) => Str::lower($category->name) === Str::lower($name))) {
            $this->newCategories[] = $name;
        }

        $this->newCategory = '';
    }

    /**
     * Save the keywords and suggest the categories again.
     */
    public function saveKeywords(): void
    {
        abort_if($this->site === null, 403);
        app(InstagramImports::class)->saveKeywords($this->site, array_intersect_key($this->keywords, $this->categories->keyBy('id')->all()));
        $this->loadRows();
        Flux::toast(text: __('Keywords saved and categories suggested again.'));
    }

    /**
     * Give every ticked post without a category the same one.
     */
    public function fillCategory(string $category): void
    {
        foreach ($this->rows as $index => $row) {
            if ($row['include'] && $row['category'] === '') {
                $this->rows[$index]['category'] = $category;
            }
        }
    }

    public function startImport(): void
    {
        $this->authorize('posts.publish');
        $site = $this->site ?? abort(403);
        abort_unless(($this->status['state'] ?? null) === 'ready', 409);

        $choices = collect($this->rows)
            ->filter(fn (array $row) => $row['include'] && ! $row['imported'] && $row['photos'] > 0)
            ->mapWithKeys(fn (array $row) => [$row['key'] => (string) $row['category']])
            ->all();

        if ($choices === []) {
            $this->addError('rows', __('Tick at least one post.'));

            return;
        }

        app(InstagramImports::class)->setStatus($this->import, ['state' => 'queued_import']);
        ImportInstagramPosts::dispatch($this->import, $site->id, (string) Auth::id(), $choices);
        unset($this->status);
        Flux::toast(variant: 'success', text: __('Importing :count posts…', ['count' => count($choices)]));
    }

    public function discard(): void
    {
        if ($this->status !== null) {
            app(InstagramImports::class)->discard($this->import);
        }

        $this->reset('import', 'rows', 'newCategories');
        unset($this->status);
    }

    protected function loadRows(): void
    {
        $this->rows = [];

        if (($this->status['state'] ?? null) !== 'ready' || $this->site === null) {
            return;
        }

        $imports = app(InstagramImports::class);
        $this->keywords = $imports->keywords($this->site) + $this->categories->mapWithKeys(fn (Category $category) => [$category->id => ''])->all();
        $done = array_flip($imports->importedKeys($this->site));

        foreach ($imports->manifest($this->import) as $post) {
            $imported = isset($done[$post['key']]);
            $photos = count($post['files']);
            $this->rows[] = [
                'key' => $post['key'],
                'date' => $post['date'],
                'caption' => $post['caption'],
                'photos' => $photos,
                'videos' => (int) $post['videos'],
                'imported' => $imported,
                'include' => ! $imported && $photos > 0,
                'category' => (string) $imports->suggest($post['caption'], $this->categories, $this->keywords),
            ];
        }
    }
}; ?>

@php
    $state = $this->status['state'] ?? null;
    $busy = in_array($state, ['queued', 'preparing', 'queued_import', 'importing'], true);
@endphp

<div class="flex w-full max-w-6xl flex-1 flex-col gap-6" @if ($busy) wire:poll.3s="refreshStatus" @endif>
    <div>
        <flux:link :href="route('admin.data')" wire:navigate class="text-sm">← {{ __('Data & backups') }}</flux:link>
        <flux:heading size="xl" class="mt-1">{{ __('Import from Instagram') }}</flux:heading>
        <flux:text class="mt-1">{{ __('Turn the posts of an Instagram data export into published news: the first photo becomes the featured image, the caption the text, the other photos follow in the article. Videos are skipped. Posts imported before are skipped too.') }}</flux:text>
    </div>

    @if ($state === null || $state === 'done')
        @if ($state === 'done')
            <flux:callout icon="check-circle" color="emerald" :heading="__('Import finished')"
                :text="__(':posts posts with :photos photos imported into :site; :categories new categories; :skipped skipped.', ['site' => $this->status['site'] ?? '', ...($this->status['counts'] ?? ['posts' => 0, 'photos' => 0, 'categories' => 0, 'skipped' => 0])])" />
        @endif
        <flux:card class="space-y-3">
            <flux:heading>{{ __('1. Upload the export') }}</flux:heading>
            <flux:text size="sm">{{ __('On Instagram: Accounts Center → Your information and permissions → Download your information → choose the account, "Some of your information" → Content (posts), format JSON, media quality high. Upload the .zip you receive, as it is.') }}</flux:text>
            <x-admin.chunked-upload :url="route('admin.instagram-import.upload')" done="exportUploaded" result="import" :max-bytes="(int) config('cms.backup_upload_max_mb') * 1024 * 1024" />
        </flux:card>
    @elseif ($busy)
        <flux:callout icon="arrow-path" color="sky" :heading="in_array($state, ['queued_import', 'importing'], true) ? __('Importing…') : __('Unpacking the export…')" :text="__('This runs in the background; you can leave this page.')" />
    @elseif ($state === 'failed')
        <flux:callout icon="exclamation-triangle" color="red" :heading="__('The export could not be used')" :text="$this->status['message'] ?? ''" />
        <div><flux:button wire:click="discard">{{ __('Start over') }}</flux:button></div>
    @elseif ($state === 'ready')
        <flux:card class="space-y-4">
            <flux:heading>{{ __('2. Site and categories') }}</flux:heading>
            <div class="grid gap-4 sm:grid-cols-2">
                <flux:select wire:model.live="siteId" :label="__('Import into')">
                    @foreach (Auth::user()->accessibleSites() as $accessible)
                        <option value="{{ $accessible->id }}">{{ $accessible->name }}</option>
                    @endforeach
                </flux:select>
                <form wire:submit="addCategory" class="flex items-end gap-2">
                    <flux:input wire:model="newCategory" :label="__('New category')" :placeholder="__('e.g. Kegiatan Santri')" class="flex-1" />
                    <flux:button type="submit" icon="plus">{{ __('Add') }}</flux:button>
                </form>
            </div>
            <flux:error name="newCategory" />

            <details class="rounded-lg border border-zinc-200 p-3 text-sm dark:border-zinc-700">
                <summary class="cursor-pointer font-medium">{{ __('Keywords for suggestions') }}</summary>
                <flux:text size="sm" class="my-2">{{ __('A post goes to the category whose name or keywords appear most in its caption and hashtags. Add words per category, separated by commas.') }}</flux:text>
                <div class="grid gap-2 sm:grid-cols-2">
                    @foreach ($this->categories as $category)
                        <flux:input wire:key="kw-{{ $category->id }}" wire:model="keywords.{{ $category->id }}" :label="$category->name" size="sm" placeholder="ngaji, kajian, …" />
                    @endforeach
                </div>
                <div class="mt-3"><flux:button size="sm" wire:click="saveKeywords">{{ __('Save and suggest again') }}</flux:button></div>
            </details>
        </flux:card>

        @php
            $selectable = collect($rows)->where('imported', false)->where('photos', '>', 0);
        @endphp
        <flux:card class="space-y-3">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <flux:heading>{{ __('3. Posts') }} <span class="font-normal text-zinc-500">· {{ trans_choice(':count post|:count posts', count($rows)) }}, {{ __(':count ticked', ['count' => collect($rows)->where('include', true)->count()]) }}</span></flux:heading>
                <flux:dropdown>
                    <flux:button size="sm" icon-trailing="chevron-down">{{ __('Category for ticked posts without one') }}</flux:button>
                    <flux:menu>
                        @foreach ($this->categories as $category)
                            <flux:menu.item wire:click="fillCategory('{{ $category->id }}')">{{ $category->name }}</flux:menu.item>
                        @endforeach
                        @foreach ($newCategories as $name)
                            <flux:menu.item wire:click="fillCategory(@js('new:'.$name))">{{ $name }} ({{ __('new') }})</flux:menu.item>
                        @endforeach
                    </flux:menu>
                </flux:dropdown>
            </div>
            <flux:error name="rows" />

            <div class="divide-y divide-zinc-200 dark:divide-zinc-700">
                @foreach ($rows as $index => $row)
                    <div wire:key="post-{{ $row['key'] }}" @class(['flex flex-wrap items-start gap-3 py-3', 'opacity-60' => $row['imported'] || $row['photos'] === 0])>
                        <input type="checkbox" wire:model.live="rows.{{ $index }}.include" class="mt-1 size-4 rounded border-zinc-300" @disabled($row['imported'] || $row['photos'] === 0)>
                        @if ($row['photos'] > 0)
                            <img src="{{ route('admin.instagram-import.photo', [$import, $row['key'], 0]) }}" alt="" loading="lazy" class="size-16 shrink-0 rounded object-cover">
                        @else
                            <div class="flex size-16 shrink-0 items-center justify-center rounded bg-zinc-100 text-xs text-zinc-500 dark:bg-zinc-800">{{ __('video') }}</div>
                        @endif
                        <div class="min-w-0 flex-1">
                            <div class="text-xs text-zinc-500">
                                {{ Carbon::parse($row['date'])->translatedFormat('d M Y') }} · {{ trans_choice(':count photo|:count photos', $row['photos']) }}
                                @if ($row['videos']) · {{ trans_choice(':count video skipped|:count videos skipped', $row['videos']) }} @endif
                                @if ($row['imported']) · <span class="font-medium">{{ __('already imported') }}</span> @endif
                                @if ($row['photos'] === 0) · <span class="font-medium">{{ __('no photo: skipped') }}</span> @endif
                            </div>
                            <div class="line-clamp-2 text-sm">{{ $row['caption'] ?: '–' }}</div>
                        </div>
                        @unless ($row['imported'] || $row['photos'] === 0)
                            <flux:select wire:model="rows.{{ $index }}.category" size="sm" class="w-full sm:w-56">
                                <option value="">{{ __('No category') }}</option>
                                @foreach ($this->categories as $category)
                                    <option value="{{ $category->id }}">{{ $category->name }}</option>
                                @endforeach
                                @foreach ($newCategories as $name)
                                    <option value="new:{{ $name }}">{{ $name }} ({{ __('new') }})</option>
                                @endforeach
                            </flux:select>
                        @endunless
                    </div>
                @endforeach
            </div>

            <div class="flex flex-wrap items-center justify-between gap-3 border-t border-zinc-200 pt-4 dark:border-zinc-700">
                <flux:button variant="ghost" wire:click="discard" wire:confirm="{{ __('Remove this upload?') }}">{{ __('Cancel') }}</flux:button>
                <flux:button variant="primary" icon="arrow-down-tray" wire:click="startImport" :disabled="$selectable->isEmpty()">{{ __('Import the ticked posts as published news') }}</flux:button>
            </div>
        </flux:card>
    @endif
</div>
