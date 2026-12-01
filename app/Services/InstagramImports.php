<?php

namespace App\Services;

use App\Enums\ContentStatus;
use App\Enums\PostType;
use App\Models\AppSetting;
use App\Models\Category;
use App\Models\MediaAsset;
use App\Models\Post;
use App\Models\Site;
use App\Models\User;
use App\Support\Audit;
use App\Support\InstagramExport;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/**
 * Instagram exports uploaded on the Data page: a staging folder per upload
 * (the zip, the extracted photos and manifest.json), progress in the cache,
 * category suggestions, and the import into published news posts.
 */
class InstagramImports
{
    public const SOURCE = 'instagram';

    public function dir(string $import): string
    {
        abort_unless(Str::isUuid($import), 404);

        return storage_path('app/private/instagram-imports/'.$import);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function status(string $import): ?array
    {
        $status = Cache::get("cms:instagram:{$import}");

        return is_array($status) ? $status : null;
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    public function setStatus(string $import, array $changes): void
    {
        Cache::put("cms:instagram:{$import}", [...($this->status($import) ?? []), ...$changes], now()->addDays(3));
    }

    /**
     * Unpack the posts and their photos (run by PrepareInstagramImport).
     */
    public function prepare(string $import): void
    {
        $export = new InstagramExport($this->dir($import).'/export.zip');
        $posts = $export->posts();
        $files = $export->extractImages($posts, $this->dir($import).'/photos');

        $manifest = array_map(fn (array $post) => [...$post, 'files' => $files[$post['key']] ?? []], $posts);
        File::put($this->dir($import).'/manifest.json', (string) json_encode($manifest, JSON_UNESCAPED_UNICODE));

        // The photos are out; the zip is not needed any more.
        File::delete($this->dir($import).'/export.zip');
    }

    /**
     * @return list<array{key: string, date: string, caption: string, images: list<string>, videos: int, files: list<string>}>
     */
    public function manifest(string $import): array
    {
        $path = $this->dir($import).'/manifest.json';
        $posts = File::exists($path) ? json_decode((string) File::get($path), true) : [];
        $manifest = [];

        foreach (is_array($posts) ? $posts : [] as $post) {
            if (! is_array($post) || ! is_string($post['key'] ?? null)) {
                continue;
            }

            $manifest[] = [
                'key' => $post['key'],
                'date' => (string) ($post['date'] ?? ''),
                'caption' => (string) ($post['caption'] ?? ''),
                'images' => array_values(array_map('strval', (array) ($post['images'] ?? []))),
                'videos' => (int) ($post['videos'] ?? 0),
                'files' => array_values(array_map('strval', (array) ($post['files'] ?? []))),
            ];
        }

        return $manifest;
    }

    /**
     * Keys of the posts already imported into the site.
     *
     * @return list<string>
     */
    public function importedKeys(Site $site): array
    {
        return array_values(Post::withoutGlobalScopes()->withTrashed()
            ->where('site_id', $site->id)
            ->where('external_source', self::SOURCE)
            ->pluck('external_id')
            ->filter()
            ->all());
    }

    /**
     * Keywords per category of a site (category id => comma-separated words).
     *
     * @return array<string, string>
     */
    public function keywords(Site $site): array
    {
        return (array) json_decode((string) AppSetting::read("instagram.keywords.{$site->id}"), true);
    }

    /**
     * @param  array<string, string>  $keywords
     */
    public function saveKeywords(Site $site, array $keywords): void
    {
        AppSetting::write("instagram.keywords.{$site->id}", (string) json_encode(array_filter(array_map('trim', $keywords)), JSON_UNESCAPED_UNICODE));
    }

    /**
     * The category whose name or keywords best match the caption's words and
     * hashtags, or null.
     *
     * @param  Collection<int, Category>  $categories
     * @param  array<string, string>  $keywords
     */
    public function suggest(string $caption, Collection $categories, array $keywords): ?string
    {
        $words = InstagramExport::words($caption);
        $best = null;
        $bestScore = 0;

        foreach ($categories as $category) {
            $terms = [
                ...InstagramExport::words($category->name),
                ...InstagramExport::words(str_replace('-', ' ', $category->slug)),
                ...array_filter(array_map(fn (string $word) => Str::lower(trim($word)), explode(',', $keywords[$category->id] ?? ''))),
            ];
            $score = 0;

            foreach (array_unique($terms) as $term) {
                $score += collect($words)->contains(fn (string $word) => $word === $term || (mb_strlen($term) >= 4 && str_starts_with($word, $term))) ? 1 : 0;
            }

            if ($score > $bestScore) {
                [$best, $bestScore] = [$category->id, $score];
            }
        }

        return $best;
    }

    /**
     * Create the chosen posts (run by ImportInstagramPosts).
     *
     * @param  array<string, string>  $choices  post key => category id or "new:Name"
     * @return array{posts: int, photos: int, categories: int, skipped: int}
     */
    public function import(string $import, Site $site, User $author, array $choices): array
    {
        $done = array_flip($this->importedKeys($site));
        $created = [];
        $counts = ['posts' => 0, 'photos' => 0, 'categories' => 0, 'skipped' => 0];
        $manifest = collect($this->manifest($import))->keyBy('key');

        foreach ($choices as $key => $choice) {
            $post = $manifest->get($key);

            if ($post === null || isset($done[$key]) || $post['files'] === []) {
                $counts['skipped']++;

                continue;
            }

            $categoryId = $this->category($site, $choice, $created);
            $date = Carbon::parse($post['date']);
            $assets = [];

            foreach ($post['files'] as $number => $file) {
                if (! File::exists($file)) {
                    continue;
                }

                $asset = MediaAsset::query()->create([
                    'site_id' => $site->id,
                    'title' => Str::limit(InstagramExport::title($post['caption'], $date), 180).($number > 0 ? ' ('.($number + 1).')' : ''),
                    'uploaded_by' => $author->id,
                ]);
                $asset->addMedia($file)->preservingOriginal()->usingFileName(Str::uuid().'.'.pathinfo($file, PATHINFO_EXTENSION))->toMediaCollection('file');
                $assets[] = $asset;
            }

            if ($assets === []) {
                $counts['skipped']++;

                continue;
            }

            $title = InstagramExport::title($post['caption'], $date);
            $entry = new Post([
                'site_id' => $site->id,
                'type' => PostType::News,
                'category_id' => $categoryId,
                'author_id' => $author->id,
                'title' => $title,
                'slug' => $this->slug($site, $title),
                'excerpt' => Str::limit(Str::squish((string) preg_replace('/#\w+/u', '', $post['caption'])), 250) ?: null,
                'body' => $this->body($post['caption'], array_slice($assets, 1)),
                'featured_image_id' => $assets[0]->id,
                'external_source' => self::SOURCE,
                'external_id' => $key,
            ]);
            $entry->forceFill(['status' => ContentStatus::Published, 'published_at' => $date, 'created_at' => $date])->save();

            $counts['posts']++;
            $counts['photos'] += count($assets);
            $done[$key] = true;
        }

        $counts['categories'] = count($created);
        Audit::record('instagram.imported', meta: ['site' => $site->key->value, ...$counts]);

        return $counts;
    }

    /**
     * Remove an upload's staging folder.
     */
    public function discard(string $import): void
    {
        File::deleteDirectory($this->dir($import));
        Cache::forget("cms:instagram:{$import}");
    }

    /**
     * @param  array<string, string>  $created  categories created by this import (lower-case name => id)
     */
    protected function category(Site $site, string $choice, array &$created): ?string
    {
        if (! str_starts_with($choice, 'new:')) {
            return $choice !== '' && Category::withoutGlobalScopes()->where('site_id', $site->id)->whereKey($choice)->exists() ? $choice : null;
        }

        $name = Str::limit(trim(substr($choice, 4)), 100, '');

        if ($name === '') {
            return null;
        }

        $existing = Category::withoutGlobalScopes()->where('site_id', $site->id)->whereRaw('lower(name) = ?', [Str::lower($name)])->value('id');

        if ($existing !== null) {
            return $existing;
        }

        if (isset($created[Str::lower($name)])) {
            return $created[Str::lower($name)];
        }

        $category = Category::withoutGlobalScopes()->create(['site_id' => $site->id, 'name' => $name, 'slug' => $this->categorySlug($site, $name)]);

        return $created[Str::lower($name)] = $category->id;
    }

    /**
     * The caption as paragraphs, then the other photos. Built from escaped
     * text and our own image URLs.
     *
     * @param  list<MediaAsset>  $photos
     */
    protected function body(string $caption, array $photos): string
    {
        $paragraphs = collect(preg_split('/\n\s*\n/', trim($caption)) ?: [])
            ->map(fn (string $paragraph) => trim($paragraph))
            ->filter()
            ->map(fn (string $paragraph) => '<p>'.nl2br(e($paragraph), false).'</p>');

        $figures = collect($photos)->map(fn (MediaAsset $asset) => '<figure><img src="'.e($asset->url()).'" alt=""></figure>');

        return $paragraphs->merge($figures)->implode("\n");
    }

    protected function slug(Site $site, string $title): string
    {
        $base = Str::limit(Str::slug($title) ?: 'instagram', 200, '');
        $slug = $base;

        for ($suffix = 2; Post::withoutGlobalScopes()->withTrashed()->where('site_id', $site->id)->where('slug', $slug)->exists(); $suffix++) {
            $slug = "{$base}-{$suffix}";
        }

        return $slug;
    }

    protected function categorySlug(Site $site, string $name): string
    {
        $base = Str::slug($name) ?: 'kategori';
        $slug = $base;

        for ($suffix = 2; Category::withoutGlobalScopes()->where('site_id', $site->id)->where('slug', $slug)->exists(); $suffix++) {
            $slug = "{$base}-{$suffix}";
        }

        return $slug;
    }
}
