<?php

use App\Enums\AuthorStatus;
use App\Enums\ContentStatus;
use App\Enums\MenuLocation;
use App\Enums\PostType;
use App\Enums\Role;
use App\Enums\SiteKey;
use App\Models\Category;
use App\Models\Menu;
use App\Models\Post;
use App\Models\Site;
use Database\Seeders\KolomAlumniSeeder;
use Database\Seeders\PondokPublikasiMenuSeeder;
use Database\Seeders\RubrikSeeder;
use Livewire\Livewire;

/*
 * Rubrik: articles by santri and alumni on the Pondok site, typed in by staff.
 */

beforeEach(function () {
    seedCms();
    $this->withoutVite();
    $this->pondok = Site::findByKey(SiteKey::Pondok);
});

function rubrikPost(Site $site, array $attributes = []): Post
{
    return Post::factory()->for($site)->status(ContentStatus::Published)->create([
        'type' => PostType::Rubrik, 'author_name' => 'Ahmad Fauzi', 'author_status' => AuthorStatus::Santri, 'author_class' => '2 Wustho', ...$attributes,
    ]);
}

test('staff write a Rubrik article with the author, status and class', function () {
    onSite(SiteKey::Pondok);
    $this->actingAs(cmsUser(Role::PondokAdmin));
    $category = Category::factory()->for($this->pondok)->create();

    $editor = Livewire::withQueryParams(['type' => 'rubrik'])->test('pages::admin.posts.edit')
        ->assertSet('type', 'rubrik')
        ->assertSee('Author name')
        ->set('title', 'Belajar di Pondok')
        ->set('body', '<p>Isi</p>')
        ->set('categoryId', $category->id)
        ->set('isFeatured', true)
        ->call('save')
        ->assertHasErrors(['authorName', 'authorClass']);

    $editor->set('authorName', 'Ahmad Fauzi')->set('authorClass', '2 Wustho')->call('save')->assertHasNoErrors();

    $post = Post::query()->sole();
    expect($post->type)->toBe(PostType::Rubrik)
        ->and($post->author_name)->toBe('Ahmad Fauzi')
        ->and($post->authorStatusLabel())->toBe('Santri kelas 2 Wustho')
        ->and($post->category_id)->toBeNull()
        ->and($post->is_featured)->toBeFalse();

    // An alumnus has no class.
    Livewire::test('pages::admin.posts.edit', ['post' => $post])
        ->assertSet('authorName', 'Ahmad Fauzi')
        ->set('authorStatus', 'alumni')->call('save')->assertHasNoErrors();
    expect($post->fresh()->authorStatusLabel())->toBe('Alumni')->and($post->fresh()->author_class)->toBeNull();

    // Turned into news, the author fields are cleared.
    Livewire::test('pages::admin.posts.edit', ['post' => $post->fresh()])->set('type', 'news')->call('save')->assertHasNoErrors();
    expect($post->fresh()->only(['author_name', 'author_status']))->toBe(['author_name' => null, 'author_status' => null]);

    Livewire::withQueryParams(['type' => 'rubrik'])->test('pages::admin.posts.index')
        ->assertSee('Articles by santri and alumni.')->assertDontSee('Belajar di Pondok');
});

test('the Mahad site has no Rubrik', function () {
    onSite(SiteKey::Mahad);
    $this->actingAs(cmsUser(Role::MahadAdmin));

    Livewire::withQueryParams(['type' => 'rubrik'])->test('pages::admin.posts.edit')
        ->assertSet('type', 'news')
        ->set('title', 'Coba')->set('type', 'rubrik')->set('authorName', 'A')->set('authorClass', '1')
        ->call('save')->assertHasErrors('type');

    $this->get('http://mahad.test/rubrik')->assertNotFound();
});

test('Rubrik has its own pages and stays out of the news', function () {
    $article = rubrikPost($this->pondok, ['title' => 'Tulisan Santri', 'slug' => 'tulisan-santri', 'is_featured' => true]);
    $other = rubrikPost($this->pondok, ['title' => 'Tulisan Alumni', 'author_status' => AuthorStatus::Alumni, 'author_class' => null]);
    $news = Post::factory()->for($this->pondok)->status(ContentStatus::Published)->create(['title' => 'Kabar Pondok', 'slug' => 'kabar-pondok']);
    rubrikPost($this->pondok, ['title' => 'Masih Draf', 'slug' => 'masih-draf', 'status' => ContentStatus::Draft, 'published_at' => null]);

    $this->get('http://pondok.test/rubrik')->assertOk()
        ->assertSee(['Tulisan Santri', 'Ahmad Fauzi · Santri kelas 2 Wustho', 'Tulisan Alumni'])
        ->assertSee('/rubrik/tulisan-santri')
        ->assertDontSee(['Kabar Pondok', 'Masih Draf']);
    $this->get('http://pondok.test/rubrik/tulisan-santri')->assertOk()
        ->assertSee(['Ahmad Fauzi', 'Santri kelas 2 Wustho', $other->title])
        ->assertDontSee([$article->author->name, $news->title]);

    $this->get('http://pondok.test/berita')->assertSee('Kabar Pondok')->assertDontSee('Tulisan Santri');
    $this->get('http://pondok.test/')->assertSee('Kabar Pondok')->assertDontSee('Tulisan Santri');
    $this->get('http://pondok.test/berita/kabar-pondok')->assertOk()->assertDontSee('Tulisan Santri');

    $this->get('http://pondok.test/berita/tulisan-santri')->assertStatus(301)->assertRedirect('http://pondok.test/rubrik/tulisan-santri');
    $this->get('http://pondok.test/rubrik/kabar-pondok')->assertNotFound();
    $this->get('http://pondok.test/rubrik/masih-draf')->assertNotFound();

    $this->get('http://pondok.test/sitemap.xml')
        ->assertSee(['http://pondok.test/rubrik<', 'http://pondok.test/rubrik/tulisan-santri', 'http://pondok.test/berita/kabar-pondok'], false)
        ->assertDontSee('/berita/tulisan-santri');
});

test('the migration moves Kolom Alumni into Rubrik, once', function () {
    $header = Menu::for($this->pondok, MenuLocation::Header);
    $berita = $header->items()->create(['label' => 'Berita', 'type' => 'url', 'url' => '#', 'sort_order' => 0]);
    $header->items()->create(['label' => 'Berita', 'parent_id' => $berita->id, 'type' => 'url', 'url' => '/berita', 'sort_order' => 0]);
    (new KolomAlumniSeeder)->run();
    (new PondokPublikasiMenuSeeder)->run();
    $category = Category::withoutGlobalScopes()->where('slug', 'kolom-alumni')->sole();
    $footerLink = Menu::for($this->pondok, MenuLocation::Footer)->items()
        ->create(['label' => 'Suara Alumni', 'type' => 'category', 'linkable_type' => 'category', 'linkable_id' => $category->id, 'sort_order' => 0]);
    $post = Post::factory()->for($this->pondok)->status(ContentStatus::Published)->create(['slug' => 'kenangan', 'category_id' => $category->id, 'is_featured' => true]);
    $trashed = Post::factory()->for($this->pondok)->create(['category_id' => $category->id]);
    $trashed->delete();
    $news = Post::factory()->for($this->pondok)->create();

    (new RubrikSeeder)->run();
    (new RubrikSeeder)->run();

    expect($post->fresh()->only(['type', 'author_status', 'category_id', 'is_featured']))
        ->toBe(['type' => PostType::Rubrik, 'author_status' => AuthorStatus::Alumni, 'category_id' => null, 'is_featured' => false])
        ->and($trashed->fresh()->type)->toBe(PostType::Rubrik)
        ->and($news->fresh()->type)->toBe(PostType::News)
        ->and(Category::withoutGlobalScopes()->whereKey($category->id)->exists())->toBeFalse()
        ->and($berita->children()->get()->map(fn ($item) => [$item->label, $item->href()])->all())->toBe([['Berita', '/berita'], ['Rubrik', '/rubrik']])
        ->and([$footerLink->fresh()->label, $footerLink->fresh()->href()])->toBe(['Suara Alumni', '/rubrik']);

    $this->get('http://pondok.test/kategori/kolom-alumni')->assertStatus(301)->assertRedirect('http://pondok.test/rubrik');
    $this->get('http://pondok.test/berita/kenangan')->assertRedirect('http://pondok.test/rubrik/kenangan');
    $this->get('http://pondok.test/rubrik/kenangan')->assertOk()->assertSee('Alumni')->assertDontSee($post->author->name);
});

test('without Kolom Alumni the migration only adds the menu link', function () {
    $header = Menu::for($this->pondok, MenuLocation::Header);
    $parent = $header->items()->create(['label' => 'Publikasi', 'type' => 'url', 'url' => '#', 'sort_order' => 0]);

    (new RubrikSeeder)->run();
    (new RubrikSeeder)->run();

    expect($parent->children()->pluck('url')->all())->toBe(['/rubrik']);
});
