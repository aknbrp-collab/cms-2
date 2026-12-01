<?php

use App\Enums\ContentStatus;
use App\Enums\Role;
use App\Enums\SiteKey;
use App\Models\Category;
use App\Models\Post;
use App\Models\Site;
use App\Services\InstagramImports;
use App\Support\ChunkedUpload;
use App\Support\InstagramExport;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;

beforeEach(function () {
    seedCms();
    Storage::fake('public');
    $this->storage = sys_get_temp_dir().DIRECTORY_SEPARATOR.'cms-ig-'.Str::random(8);
    File::ensureDirectoryExists($this->storage.'/app/private');
    File::ensureDirectoryExists($this->storage.'/framework/cache');
    $this->originalStorage = $this->app->storagePath();
    $this->app->useStoragePath($this->storage);
    $this->pondok = Site::findByKey(SiteKey::Pondok);
});

afterEach(function () {
    $this->app->useStoragePath($this->originalStorage);
    File::deleteDirectory($this->storage);
});

/**
 * Instagram's way of writing UTF-8 text: every byte as its own character.
 */
function instagramMojibake(string $text): string
{
    return mb_convert_encoding($text, 'UTF-8', 'ISO-8859-1');
}

/**
 * An export zip like Instagram's (newer layout inside a top folder, or the old flat layout).
 */
function instagramExportZip(string $dir, bool $newLayout = true): string
{
    $root = $newLayout ? 'instagram-darulamanah-2026-11-30/' : '';
    $postsFile = $root.($newLayout ? 'your_instagram_activity/content/posts_1.json' : 'content/posts_1.json');
    $photo = UploadedFile::fake()->image('foto.jpg', 640, 640)->getContent();

    $posts = [
        // A carousel: caption and date on the post.
        [
            'title' => instagramMojibake("Kajian Kitab bersama santri 😊\n\nAlhamdulillah, pengajian rutin berjalan lancar. #kajian #santri"),
            'creation_timestamp' => Carbon::parse('2025-03-10 08:00')->timestamp,
            'media' => [
                ['uri' => 'media/posts/202503/carousel-1.jpg', 'creation_timestamp' => Carbon::parse('2025-03-10 08:00')->timestamp, 'title' => ''],
                ['uri' => 'media/posts/202503/carousel-2.jpg', 'creation_timestamp' => Carbon::parse('2025-03-10 08:00')->timestamp, 'title' => ''],
                ['uri' => 'media/posts/202503/carousel-3.mp4', 'creation_timestamp' => Carbon::parse('2025-03-10 08:00')->timestamp, 'title' => ''],
            ],
        ],
        // A single photo: caption and date on the media item.
        ['media' => [['uri' => 'media/posts/202401/single.jpg', 'creation_timestamp' => Carbon::parse('2024-01-05 10:00')->timestamp, 'title' => 'Juara MTQ tingkat kabupaten #prestasi']]],
        // A video only.
        ['media' => [['uri' => 'media/posts/202406/reel.mp4', 'creation_timestamp' => Carbon::parse('2024-06-01 10:00')->timestamp, 'title' => 'Video haflah']]],
    ];

    $path = $dir.'/instagram-'.Str::random(6).'.zip';
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString($postsFile, json_encode($posts));
    foreach (['202503/carousel-1.jpg', '202503/carousel-2.jpg', '202401/single.jpg'] as $file) {
        $zip->addFromString($root.'media/posts/'.$file, $photo);
    }
    $zip->addFromString($root.'media/posts/202503/carousel-3.mp4', 'video');
    $zip->addFromString($root.'media/posts/202406/reel.mp4', 'video');
    $zip->close();

    return $path;
}

test('the export is read in both layouts: captions repaired, photos and videos counted, oldest first', function (bool $newLayout) {
    $posts = (new InstagramExport(instagramExportZip($this->storage, $newLayout)))->posts();

    expect($posts)->toHaveCount(3)
        ->and(array_column($posts, 'caption'))->toBe(['Juara MTQ tingkat kabupaten #prestasi', 'Video haflah', "Kajian Kitab bersama santri 😊\n\nAlhamdulillah, pengajian rutin berjalan lancar. #kajian #santri"])
        ->and(array_map('count', array_column($posts, 'images')))->toBe([1, 0, 2])
        ->and(array_column($posts, 'videos'))->toBe([0, 1, 1]);
})->with(['newer layout' => true, 'older layout' => false]);

test('an export without posts is refused with advice', function () {
    $path = $this->storage.'/kosong.zip';
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::CREATE);
    $zip->addFromString('index.html', '<html></html>');
    $zip->close();

    expect(fn () => (new InstagramExport($path))->posts())->toThrow(RuntimeException::class, 'JSON format');
});

test('titles come from the first caption line without hashtags', function () {
    $date = Carbon::parse('2025-03-10');

    expect(InstagramExport::title("#santri\nKajian Kitab bersama santri #kajian\nBaris kedua", $date))->toBe('Kajian Kitab bersama santri')
        ->and(InstagramExport::title('#saja #hashtag', $date))->toBe('Instagram post 10 March 2025');
});

test('categories are suggested from names, slugs and keywords', function () {
    $kajian = Category::query()->create(['site_id' => $this->pondok->id, 'name' => 'Kajian Kitab', 'slug' => 'kajian-kitab']);
    $prestasi = Category::query()->create(['site_id' => $this->pondok->id, 'name' => 'Prestasi Santri', 'slug' => 'prestasi-santri']);
    $kegiatan = Category::query()->create(['site_id' => $this->pondok->id, 'name' => 'Kegiatan', 'slug' => 'kegiatan']);
    $categories = Category::withoutGlobalScopes()->get();
    $imports = app(InstagramImports::class);

    expect($imports->suggest('Pengajian #kajian kitab kuning', $categories, []))->toBe($kajian->id)
        ->and($imports->suggest('Juara MTQ #prestasi', $categories, []))->toBe($prestasi->id)
        ->and($imports->suggest('Haflah akhirussanah', $categories, []))->toBeNull()
        ->and($imports->suggest('Haflah akhirussanah', $categories, [$kegiatan->id => 'haflah, wisuda']))->toBe($kegiatan->id);
});

test('an uploaded export is unpacked, previewed and imported as published news, once', function () {
    $this->actingAs($admin = cmsUser(Role::Superadmin));
    onSite(SiteKey::Pondok);
    $prestasi = Category::query()->create(['site_id' => $this->pondok->id, 'name' => 'Prestasi', 'slug' => 'prestasi']);
    $file = instagramExportZip($this->storage);

    $response = $this->postJson(route('admin.instagram-import.upload'), [
        'upload_id' => (string) Str::uuid(), 'index' => 0, 'chunks' => 1, 'size' => filesize($file), 'name' => 'instagram.zip',
        'chunk' => UploadedFile::fake()->createWithContent('chunk', (string) file_get_contents($file)),
    ])->assertOk();
    $import = $response->json('import');
    expect(app(InstagramImports::class)->status($import))->toMatchArray(['state' => 'ready'])
        ->and(File::exists($this->storage.'/app/private/instagram-imports/'.$import.'/export.zip'))->toBeFalse();

    $page = Livewire::withQueryParams(['import' => $import])->test('pages::admin.instagram-import')
        ->set('siteId', $this->pondok->id)
        ->assertSee(['3 posts', 'Juara MTQ', 'no photo: skipped', '1 video skipped'])
        ->assertSet('rows.0.category', $prestasi->id)
        ->assertSet('rows.1.include', false)
        ->set('newCategory', 'Kajian Kitab')
        ->call('addCategory')
        ->set('rows.2.category', 'new:Kajian Kitab');

    $this->get(route('admin.instagram-import.photo', [$import, $page->get('rows.0.key'), 0]))->assertOk();

    $page->call('startImport')->assertHasNoErrors();

    $posts = Post::withoutGlobalScopes()->where('external_source', 'instagram')->orderBy('published_at')->get();
    expect($posts)->toHaveCount(2)
        ->and($posts->pluck('title')->all())->toBe(['Juara MTQ tingkat kabupaten', 'Kajian Kitab bersama santri 😊'])
        ->and($posts->every(fn (Post $post) => $post->status === ContentStatus::Published && $post->author_id === $admin->id && $post->featured_image_id !== null))->toBeTrue()
        ->and($posts[0]->category_id)->toBe($prestasi->id)
        ->and($posts[1]->category->name)->toBe('Kajian Kitab')
        ->and($posts[1]->published_at->toDateString())->toBe('2025-03-10')
        ->and($posts[1]->body)->toContain('<p>Alhamdulillah, pengajian rutin berjalan lancar. #kajian #santri</p>')->toContain('<figure><img src=')
        ->and(app(InstagramImports::class)->status($import))->toMatchArray(['state' => 'done', 'counts' => ['posts' => 2, 'photos' => 3, 'categories' => 1, 'skipped' => 0]])
        ->and(File::isDirectory($this->storage.'/app/private/instagram-imports/'.$import))->toBeFalse();

    // The same export again: everything is marked as imported.
    $again = $this->postJson(route('admin.instagram-import.upload'), [
        'upload_id' => (string) Str::uuid(), 'index' => 0, 'chunks' => 1, 'size' => filesize($file), 'name' => 'instagram.zip',
        'chunk' => UploadedFile::fake()->createWithContent('chunk', (string) file_get_contents($file)),
    ])->json('import');
    Livewire::withQueryParams(['import' => $again])->test('pages::admin.instagram-import')
        ->set('siteId', $this->pondok->id)
        ->assertSee('already imported')
        ->call('startImport')
        ->assertHasErrors('rows');
    expect(Post::withoutGlobalScopes()->where('external_source', 'instagram')->count())->toBe(2);
});

test('only the uploader sees the preview, and only publishers may import', function () {
    $this->actingAs(cmsUser(Role::Superadmin));
    $file = instagramExportZip($this->storage);
    $import = $this->postJson(route('admin.instagram-import.upload'), [
        'upload_id' => (string) Str::uuid(), 'index' => 0, 'chunks' => 1, 'size' => filesize($file), 'name' => 'instagram.zip',
        'chunk' => UploadedFile::fake()->createWithContent('chunk', (string) file_get_contents($file)),
    ])->json('import');
    $key = app(InstagramImports::class)->manifest($import)[0]['key'];

    $this->actingAs(cmsUser(Role::ManagingEditor));
    $this->get(route('admin.instagram-import.photo', [$import, $key, 0]))->assertNotFound();
    Livewire::withQueryParams(['import' => $import])->test('pages::admin.instagram-import')->assertSet('import', '');

    $this->actingAs(cmsUser(Role::SocialMediaManager));
    $this->get(route('admin.instagram-import'))->assertForbidden();
    expect(ChunkedUpload::CHUNK_SIZE)->toBe(8 * 1024 * 1024);
});
