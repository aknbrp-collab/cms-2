<?php

namespace Database\Seeders;

use App\Enums\MenuLocation;
use App\Enums\SiteKey;
use App\Models\Menu;
use App\Models\MenuItem;
use App\Models\Site;
use App\Support\CurrentSite;
use Illuminate\Database\Seeder;

/**
 * Pondok header menu after the second after-deploy review: "Program
 * Pendidikan" moves under "Profil" with its links, and the "Berita" dropdown
 * becomes "Publikasi" without "Agenda". Each step is skipped when the admin
 * no longer has those dropdowns. Safe to run more than once.
 */
class PondokPublikasiMenuSeeder extends Seeder
{
    public function run(): void
    {
        $site = Site::query()->where('key', SiteKey::Pondok->value)->first();

        if (! $site) {
            return;
        }

        app(CurrentSite::class)->using($site, function () use ($site) {
            $menu = Menu::for($site, MenuLocation::Header);

            $this->moveProgramsUnderProfile($menu);
            $this->renameNewsDropdown($menu);
        });
    }

    protected function moveProgramsUnderProfile(Menu $menu): void
    {
        $profile = $this->dropdown($menu, 'Profil');
        $programs = $this->dropdown($menu, ProgramPendidikanSeeder::MENU_LABEL);

        if ($profile === null || $programs === null) {
            return;
        }

        $programs->update([
            'parent_id' => $profile->id,
            'sort_order' => (int) $profile->children()->max('sort_order') + 1,
        ]);
    }

    protected function renameNewsDropdown(Menu $menu): void
    {
        $news = $this->dropdown($menu, 'Berita');

        if ($news === null || $menu->rootItems()->where('label', 'Publikasi')->exists()) {
            return;
        }

        $news->update(['label' => 'Publikasi']);
        $news->children()->where('url', '/agenda')->get()->each(fn (MenuItem $item) => $item->delete());
    }

    /**
     * The top-level item with this label, when it has links of its own.
     */
    protected function dropdown(Menu $menu, string $label): ?MenuItem
    {
        return $menu->rootItems()->where('label', $label)->has('children')->first();
    }
}
