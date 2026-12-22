<?php

namespace Database\Seeders;

use App\Enums\MenuItemType;
use App\Enums\MenuLocation;
use App\Enums\SiteKey;
use App\Models\Menu;
use App\Models\Site;
use App\Support\CurrentSite;
use Database\Seeders\Concerns\AddsHeaderMenuItems;
use Illuminate\Database\Seeder;

/**
 * Pondok "Download" link at the end of the "Publikasi" dropdown. Safe to
 * run more than once.
 */
class DownloadMenuSeeder extends Seeder
{
    use AddsHeaderMenuItems;

    public function run(): void
    {
        $site = Site::query()->where('key', SiteKey::Pondok->value)->first();

        if (! $site) {
            return;
        }

        app(CurrentSite::class)->using($site, function () use ($site) {
            if (Menu::for($site, MenuLocation::Header)->items()->where('url', '/download')->exists()) {
                return;
            }

            $this->addHeaderChild($site, 'Publikasi', 'Download', ['type' => MenuItemType::Url, 'url' => '/download']);
        });
    }
}
