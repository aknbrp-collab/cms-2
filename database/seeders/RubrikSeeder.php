<?php

namespace Database\Seeders;

use App\Enums\AuthorStatus;
use App\Enums\MenuItemType;
use App\Enums\MenuLocation;
use App\Enums\PostType;
use App\Enums\SiteKey;
use App\Models\Category;
use App\Models\Menu;
use App\Models\MenuItem;
use App\Models\Post;
use App\Models\Site;
use App\Support\CurrentSite;
use Database\Seeders\Concerns\AddsHeaderMenuItems;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Pondok "Rubrik" replaces "Kolom Alumni": its posts become Rubrik articles
 * by alumni, links to it point to /rubrik, and the category goes. Old
 * addresses redirect (SiteController). Safe to run more than once.
 */
class RubrikSeeder extends Seeder
{
    use AddsHeaderMenuItems;

    public const LABEL = 'Rubrik';

    public const URL = '/rubrik';

    public function run(): void
    {
        $site = Site::query()->where('key', SiteKey::Pondok->value)->first();

        if (! $site) {
            return;
        }

        app(CurrentSite::class)->using($site, fn () => DB::transaction(function () use ($site) {
            $category = Category::query()->where('site_id', $site->id)->where('slug', 'kolom-alumni')->first();

            if ($category) {
                $this->movePosts($category);
                $this->repointLinks($category);
                $category->delete();
            }

            $this->addMenuLink($site);
        }));
    }

    /**
     * Drafts and trashed posts move too. The staff account that entered a
     * post is not its author, so the author's name stays empty.
     */
    protected function movePosts(Category $category): void
    {
        Post::withoutGlobalScopes()->where('category_id', $category->id)->toBase()->update([
            'type' => PostType::Rubrik->value,
            'author_status' => AuthorStatus::Alumni->value,
            'category_id' => null,
            'is_featured' => false,
        ]);
    }

    /**
     * Links to the category, in any menu. A label the admin changed is kept.
     */
    protected function repointLinks(Category $category): void
    {
        MenuItem::query()
            ->where('linkable_type', 'category')
            ->where('linkable_id', $category->id)
            ->get()
            ->each(fn (MenuItem $item) => $item->update([
                'label' => $item->label === KolomAlumniSeeder::NAME ? self::LABEL : $item->label,
                'type' => MenuItemType::Url,
                'url' => self::URL,
                'linkable_type' => null,
                'linkable_id' => null,
            ]));
    }

    protected function addMenuLink(Site $site): void
    {
        $menu = Menu::for($site, MenuLocation::Header);

        if ($menu->items()->where('url', self::URL)->exists()) {
            return;
        }

        $parent = $menu->items()->whereNull('parent_id')->where('label', 'Publikasi')->exists() ? 'Publikasi' : 'Berita';

        $this->addHeaderChild($site, $parent, self::LABEL, ['type' => MenuItemType::Url, 'url' => self::URL]);
    }
}
