<?php

use App\Enums\MenuLocation;
use App\Enums\Role;
use App\Enums\SiteKey;
use App\Models\Download;
use App\Models\MediaAsset;
use App\Models\Menu;
use App\Models\Site;
use Database\Seeders\DownloadMenuSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
 * Download page of the Pondok site: PDF and Word files uploaded by staff.
 */

beforeEach(function () {
    seedCms();
    $this->withoutVite();
    Storage::fake('public');
    config(['media-library.disk_name' => 'public']);
    $this->pondok = Site::findByKey(SiteKey::Pondok);
});

function documentAsset(Site $site, string $name = 'formulir.pdf', string $content = '%PDF-1.4 isi'): MediaAsset
{
    $asset = MediaAsset::factory()->create(['site_id' => $site->id]);
    $asset->addMedia(UploadedFile::fake()->createWithContent($name, $content))->toMediaCollection('file');

    return $asset;
}

function publishedDownload(Site $site, array $attributes = []): Download
{
    $download = Download::query()->create(['site_id' => $site->id, 'title' => 'Formulir Pendaftaran', ...$attributes]);
    $download->forceFill(['is_published' => $attributes['is_published'] ?? true])->save();

    return $download;
}

test('staff add a PDF or Word file and an editor publishes it', function () {
    onSite(SiteKey::Pondok);
    $this->actingAs(cmsUser(Role::PondokAdmin));
    $pdf = documentAsset($this->pondok);
    $sheet = documentAsset($this->pondok, 'data.xlsx', 'xlsx');

    $form = Livewire::test('pages::admin.resource', ['resource' => 'downloads'])
        ->call('create')
        ->set('data.title', 'Formulir Pendaftaran')
        ->call('save')->assertHasErrors('data.file_id')
        ->set('data.file_id', $sheet->id)->call('save')->assertHasErrors('data.file_id')
        ->set('data.file_id', $pdf->id)->set('data.category', 'Formulir')->call('save')->assertHasNoErrors()
        ->assertSee('Formulir · PDF');

    $download = Download::query()->sole();
    expect($download->is_published)->toBeFalse();
    $form->call('togglePublished', $download->id)->assertForbidden();

    $this->actingAs(cmsUser(Role::ManagingEditor));
    Livewire::test('pages::admin.resource', ['resource' => 'downloads'])->call('togglePublished', $download->id);
    expect($download->fresh()->is_published)->toBeTrue();
});

test('the file picker takes only PDF and Word files here', function () {
    onSite(SiteKey::Pondok);
    $this->actingAs(cmsUser(Role::PondokAdmin));
    documentAsset($this->pondok)->update(['title' => 'Berkas PDF']);
    documentAsset($this->pondok, 'data.xlsx', 'xlsx')->update(['title' => 'Berkas Excel']);

    Livewire::test('admin.media-picker', ['kind' => 'pdf_word'])
        ->assertSee('Berkas PDF')->assertDontSee('Berkas Excel')
        ->set('upload', UploadedFile::fake()->create('data.xlsx', 10))->assertHasErrors('upload')
        ->set('upload', UploadedFile::fake()->create('brosur.docx', 10))->assertHasNoErrors();
    expect(MediaAsset::query()->where('title', 'Brosur')->exists())->toBeTrue();
});

test('the public page lists published files by category and sends them under a readable name', function () {
    $loose = publishedDownload($this->pondok, ['title' => 'Kalender', 'file_id' => documentAsset($this->pondok, 'k.docx', 'word')->id]);
    $form = publishedDownload($this->pondok, ['category' => 'Formulir', 'description' => 'Untuk santri baru', 'sort_order' => 1, 'file_id' => documentAsset($this->pondok)->id]);
    $hidden = publishedDownload($this->pondok, ['title' => 'Belum Terbit', 'is_published' => false, 'file_id' => documentAsset($this->pondok)->id]);
    $empty = publishedDownload($this->pondok, ['title' => 'Tanpa Berkas']);

    $this->get('http://pondok.test/download')->assertOk()
        ->assertSeeInOrder(['Formulir', 'Formulir Pendaftaran', 'Untuk santri baru', 'PDF ·', 'Lainnya', 'Kalender', 'Word ·'])
        ->assertDontSee(['Belum Terbit', 'Tanpa Berkas']);

    $response = $this->get("http://pondok.test/download/{$form->id}")->assertOk()->assertDownload('formulir-pendaftaran.pdf');
    expect($response->streamedContent())->toBe('%PDF-1.4 isi');
    $this->get("http://pondok.test/download/{$loose->id}")->assertDownload('kalender.docx');

    $this->get("http://pondok.test/download/{$hidden->id}")->assertNotFound();
    $this->get("http://pondok.test/download/{$empty->id}")->assertNotFound();
    $this->get('http://mahad.test/download')->assertNotFound();
    $this->get("http://mahad.test/download/{$form->id}")->assertNotFound();
    $this->get('http://pondok.test/sitemap.xml')->assertSee('http://pondok.test/download<', false);
});

test('the menu link is added under Publikasi, once', function () {
    $menu = Menu::for($this->pondok, MenuLocation::Header);
    $parent = $menu->items()->create(['label' => 'Publikasi', 'type' => 'url', 'url' => '#', 'sort_order' => 0]);

    (new DownloadMenuSeeder)->run();
    (new DownloadMenuSeeder)->run();

    expect($parent->children()->pluck('url')->all())->toBe(['/download']);
});
