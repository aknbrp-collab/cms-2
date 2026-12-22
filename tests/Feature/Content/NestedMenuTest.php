<?php

use App\Enums\MenuLocation;
use App\Enums\Role;
use App\Enums\SiteKey;
use App\Models\Menu;
use App\Models\MenuItem;
use App\Models\Site;
use Database\Seeders\PondokPublikasiMenuSeeder;
use Database\Seeders\ProgramPendidikanSeeder;
use Livewire\Livewire;

/*
 * Three-level menus, and the Pondok menu of the second after-deploy review.
 */

beforeEach(function () {
    seedCms();
    $this->withoutVite();
    $this->pondok = Site::findByKey(SiteKey::Pondok);
    $this->menu = Menu::for($this->pondok, MenuLocation::Header);
});

function menuLink(Menu $menu, string $label, ?MenuItem $parent = null, string $url = '#', int $order = 0): MenuItem
{
    return $menu->items()->create(['label' => $label, 'type' => 'url', 'url' => $url, 'parent_id' => $parent?->id, 'sort_order' => $order]);
}

test('the header shows three levels and leaves out hidden links at every level', function (string $host, SiteKey $key) {
    $menu = Menu::for(Site::findByKey($key), MenuLocation::Header);
    $profile = menuLink($menu, 'Induk Satu');
    $programs = menuLink($menu, 'Induk Dua', $profile);
    menuLink($menu, 'Cucu Tampil', $programs, '/cucu-tampil');
    menuLink($menu, 'Cucu Rahasia', $programs, '/cucu-rahasia', 1)->forceFill(['is_hidden' => true])->save();

    // Once in the desktop header and once in the mobile menu.
    $html = $this->get("http://{$host}/")->assertOk()->assertDontSee('Cucu Rahasia')->getContent();
    expect(substr_count($html, 'href="/cucu-tampil"'))->toBe(2);

    $programs->forceFill(['is_hidden' => true])->save();
    $this->get("http://{$host}/")->assertDontSee('Cucu Tampil');
})->with([
    'pondok' => ['pondok.test', SiteKey::Pondok],
    'mahad' => ['mahad.test', SiteKey::Mahad],
]);

test('the menu editor allows three levels and no more', function () {
    $this->actingAs(cmsUser(Role::PondokAdmin));
    onSite(SiteKey::Pondok);
    $profile = menuLink($this->menu, 'Profil');
    $programs = menuLink($this->menu, 'Program', order: 1);
    $tahfidz = menuLink($this->menu, 'Tahfidz', $programs);

    // A dropdown moves under another one and keeps its links.
    Livewire::test('pages::admin.menus')
        ->call('edit', $programs->id)
        ->set('parentId', $profile->id)
        ->call('save')
        ->assertHasNoErrors()
        ->assertSee(['Program', 'Tahfidz']);
    expect($programs->fresh()->parent_id)->toBe($profile->id)
        ->and($tahfidz->fresh()->parent_id)->toBe($programs->id);

    // A link can be added on the third level, but nothing below it.
    Livewire::test('pages::admin.menus')
        ->call('create', $programs->id)->set('label', 'PDF Ulya')->set('url', '/ulya')->call('save')->assertHasNoErrors()
        ->call('create', $tahfidz->id)->set('label', 'Terlalu Dalam')->set('url', '/x')->call('save')->assertHasErrors('parentId');

    // A three-level branch stays at the top, and no item goes under itself or its own sub-links.
    $other = menuLink($this->menu, 'Lain', order: 2);
    foreach ([$other, $profile, $programs, $tahfidz] as $parent) {
        Livewire::test('pages::admin.menus')
            ->call('edit', $profile->id)->set('parentId', $parent->id)->call('save')->assertHasErrors('parentId');
    }
    Livewire::test('pages::admin.menus')
        ->call('edit', $programs->id)->set('parentId', $tahfidz->id)->call('save')->assertHasErrors('parentId')
        ->set('parentId', null)->call('save')->assertHasNoErrors();
    expect($programs->fresh()->parent_id)->toBeNull()->and($programs->children()->count())->toBe(2);
});

test('the migration moves Program Pendidikan under Profil and turns Berita into Publikasi, once', function () {
    $profile = menuLink($this->menu, 'Profil');
    menuLink($this->menu, 'Sejarah', $profile, '/sejarah');
    $news = menuLink($this->menu, 'Berita', order: 1);
    foreach ([['Berita', '/berita'], ['Pengumuman', '/pengumuman'], ['Agenda', '/agenda'], ['Kolom Alumni', '/kategori/kolom-alumni']] as $order => [$label, $url]) {
        menuLink($this->menu, $label, $news, $url, $order);
    }
    (new ProgramPendidikanSeeder)->run();

    (new PondokPublikasiMenuSeeder)->run();
    (new PondokPublikasiMenuSeeder)->run();
    (new ProgramPendidikanSeeder)->run();

    expect($this->menu->rootItems()->pluck('label')->all())->toBe(['Profil', 'Publikasi'])
        ->and($profile->children()->pluck('label')->all())->toBe(['Sejarah', 'Program Pendidikan'])
        ->and($profile->children()->where('label', 'Program Pendidikan')->sole()->children()->pluck('label')->all())->toBe(['Tahfidz', 'PDF Wustho', 'PDF Ulya', "Ma'had Aly"])
        ->and($news->children()->pluck('label')->all())->toBe(['Berita', 'Pengumuman', 'Kolom Alumni']);
    $this->get('http://pondok.test/agenda')->assertOk();
});

test('the migration leaves a menu without those dropdowns alone', function () {
    menuLink($this->menu, 'Tentang');
    menuLink($this->menu, 'Berita', url: '/berita', order: 1);

    (new PondokPublikasiMenuSeeder)->run();

    expect($this->menu->items()->pluck('label')->all())->toBe(['Tentang', 'Berita']);
});
