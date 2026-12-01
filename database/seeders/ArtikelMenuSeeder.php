<?php

namespace Database\Seeders;

use App\Enums\ArticleCategory;
use App\Enums\MenuItemType;
use App\Enums\MenuLocation;
use App\Enums\SiteKey;
use App\Models\Menu;
use App\Models\MenuItem;
use App\Models\Site;
use App\Support\CurrentSite;
use Illuminate\Database\Seeder;

/**
 * Ma'had header menu for the Artikel section (SIAKAD contract 1.3): the
 * "Publikasi & Riset" dropdown becomes "Publikasi", loses its links to the
 * removed repository (/publikasi…) and starts with the three article
 * categories. Leaves the menu alone when the admin no longer has that
 * dropdown. Safe to run more than once.
 */
class ArtikelMenuSeeder extends Seeder
{
    public const LABEL = 'Publikasi';

    public const OLD_LABEL = 'Publikasi & Riset';

    public function run(): void
    {
        $site = Site::query()->where('key', SiteKey::Mahad->value)->first();

        if (! $site) {
            return;
        }

        app(CurrentSite::class)->using($site, function () use ($site) {
            $menu = Menu::for($site, MenuLocation::Header);
            $parent = $menu->items()->whereNull('parent_id')->whereIn('label', [self::OLD_LABEL, self::LABEL])->orderBy('sort_order')->first();

            if (! $parent instanceof MenuItem) {
                return;
            }

            $parent->update(['label' => self::LABEL]);
            $parent->children()->where(fn ($query) => $query->where('url', '/publikasi')->orWhereLike('url', '/publikasi?%')->orWhereLike('url', '/publikasi/%'))->delete();

            $articleLinks = [];

            foreach (ArticleCategory::cases() as $category) {
                $url = '/artikel/'.$category->value;
                $articleLinks[] = $parent->children()->where('url', $url)->first()
                    ?? $menu->items()->create(['parent_id' => $parent->id, 'label' => $category->label(), 'type' => MenuItemType::Url, 'url' => $url]);
            }

            // The categories first, then the other links in their current order.
            $others = $parent->children()->whereNotIn('id', array_map(fn (MenuItem $item) => $item->id, $articleLinks))->orderBy('sort_order')->get()->all();

            foreach ([...$articleLinks, ...$others] as $order => $item) {
                $item->update(['sort_order' => $order]);
            }
        });
    }
}
