<?php

use App\Enums\ArticleCategory;
use App\Enums\ContentStatus;
use App\Enums\PublicationType;
use App\Enums\SiteKey;
use App\Models\Lecturer;
use App\Models\Publication;
use App\Models\Site;
use Illuminate\Support\Str;

/*
 * The Artikel section of the Ma'had site (SIAKAD contract 1.3).
 */

beforeEach(function () {
    seedCms();
    $this->withoutVite();
    $this->mahad = Site::findByKey(SiteKey::Mahad);
});

function siakadArticle(Site $site, string $title, ArticleCategory $category, array $attributes = []): Publication
{
    return Publication::factory()->for($site)->status(ContentStatus::Published)->create([
        'type' => PublicationType::Article, 'category' => $category, 'title' => $title, 'slug' => Str::slug($title),
        'authors' => 'Ahmad Fauzi', 'abstract' => 'Ringkasan '.$title, 'body' => '<p>Isi '.$title.'</p>', 'keywords' => 'hadits, sanad',
        ...$attributes,
    ]);
}

test('the section lists articles by category, apart from the repository', function () {
    siakadArticle($this->mahad, 'Sanad dan Matan', ArticleCategory::KajianHadits);
    siakadArticle($this->mahad, 'Catatan dari Pesantren', ArticleCategory::Mozaik);
    Publication::factory()->for($this->mahad)->status(ContentStatus::Published)->create(['title' => 'Hukum Akad Digital', 'type' => PublicationType::BahtsulMasail]);

    $this->get('http://mahad.test/artikel')->assertOk()
        ->assertSee(['Sanad dan Matan', 'Catatan dari Pesantren', 'Kajian Umum'])
        ->assertDontSee('Hukum Akad Digital');
    $this->get('http://mahad.test/artikel/mozaik')->assertOk()
        ->assertSee('Catatan dari Pesantren')
        ->assertDontSee('Sanad dan Matan');
    $this->get('http://mahad.test/artikel/kajian-umum')->assertOk()->assertSee('Belum ada artikel.');
    $this->get('http://mahad.test/artikel/fiqh')->assertNotFound();

    $this->get('http://mahad.test/publikasi')->assertOk()->assertSee('Hukum Akad Digital')->assertDontSee('Sanad dan Matan');
    $this->get('http://pondok.test/artikel')->assertNotFound();
});

test('an article page shows the article and sends old addresses to the current one', function () {
    $article = siakadArticle($this->mahad, 'Sanad dan Matan', ArticleCategory::KajianHadits);
    siakadArticle($this->mahad, 'Hadits Ahad', ArticleCategory::KajianHadits);
    Publication::factory()->for($this->mahad)->create(['type' => PublicationType::Article, 'category' => ArticleCategory::KajianHadits, 'slug' => 'konsep', 'title' => 'Konsep']);

    $this->get('http://mahad.test/artikel/kajian-hadits/sanad-dan-matan')->assertOk()
        ->assertSee(['Sanad dan Matan', 'Ahmad Fauzi', '<p>Isi Sanad dan Matan</p>', 'hadits, sanad', 'Hadits Ahad'], false)
        ->assertSee('http://mahad.test/artikel/kajian-hadits', false);

    // Moved to another category, or reached through the repository address.
    $article->update(['category' => ArticleCategory::Mozaik]);
    $this->get('http://mahad.test/artikel/kajian-hadits/sanad-dan-matan')->assertStatus(301)->assertRedirect('http://mahad.test/artikel/mozaik/sanad-dan-matan');
    $this->get('http://mahad.test/publikasi/sanad-dan-matan')->assertStatus(301)->assertRedirect('http://mahad.test/artikel/mozaik/sanad-dan-matan');

    $this->get('http://mahad.test/artikel/tidak-ada/sanad-dan-matan')->assertNotFound();
    $this->get('http://mahad.test/artikel/kajian-hadits/konsep')->assertNotFound();
});

test('the home page shows the newest three articles', function () {
    foreach (range(1, 4) as $day) {
        siakadArticle($this->mahad, "Tulisan Ke {$day}", ArticleCategory::KajianUmum, ['published_at' => now()->subDays(10 - $day)]);
    }

    $this->get('http://mahad.test/')->assertOk()
        ->assertSee(['Tulisan Ke 4', 'Tulisan Ke 3', 'Tulisan Ke 2', 'http://mahad.test/artikel'], false)
        ->assertDontSee('Tulisan Ke 1')
        ->assertDontSee('Kunjungi repositori');
});

test('lecturer profiles list their articles', function () {
    $lecturer = Lecturer::query()->create(['site_id' => $this->mahad->id, 'name' => 'Dr. Ahmad Fauzi, M.Ag.', 'slug' => 'fauzi']);
    $lecturer->forceFill(['is_published' => true])->save();
    siakadArticle($this->mahad, 'Sanad dan Matan', ArticleCategory::KajianHadits);
    Publication::factory()->for($this->mahad)->status(ContentStatus::Published)->create(['title' => 'Riset Fauzi', 'authors' => 'Ahmad Fauzi', 'type' => PublicationType::Research]);

    $this->get('http://mahad.test/dosen/fauzi')->assertOk()
        ->assertSee(['Sanad dan Matan', 'http://mahad.test/artikel/kajian-hadits/sanad-dan-matan'], false)
        ->assertDontSee('Riset Fauzi');
});

test('the sitemap lists the section and its articles', function () {
    siakadArticle($this->mahad, 'Sanad dan Matan', ArticleCategory::KajianHadits);

    $this->get('http://mahad.test/sitemap.xml')->assertOk()
        ->assertSee([
            'http://mahad.test/artikel</loc>',
            'http://mahad.test/artikel/mozaik</loc>',
            'http://mahad.test/artikel/kajian-hadits/sanad-dan-matan</loc>',
        ], false)
        ->assertDontSee('http://mahad.test/publikasi/sanad-dan-matan', false);
});
