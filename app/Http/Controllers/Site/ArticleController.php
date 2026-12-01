<?php

namespace App\Http\Controllers\Site;

use App\Enums\ArticleCategory;
use App\Http\Controllers\Controller;
use App\Models\Publication;
use App\Models\Site;
use App\Support\Seo;
use App\Support\SiteTheme;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;

/**
 * The Artikel section of the Ma'had site: articles written in SIAKAD by
 * mahasantri and muhadhir (contract 1.3), grouped by category.
 */
class ArticleController extends Controller
{
    public function __construct(protected SiteTheme $theme) {}

    public function index(?string $category = null): View
    {
        $site = $this->site();
        $current = $category === null ? null : (ArticleCategory::tryFrom($category) ?? abort(404));

        return $this->theme->view('articles.index', [
            'seo' => Seo::forSite($site, $current?->label() ?? __('Artikel')),
            'category' => $current,
            'categories' => ArticleCategory::cases(),
            'articles' => Publication::query()
                ->articles()
                ->published()
                ->with('image.media')
                ->when($current, fn ($query, ArticleCategory $current) => $query->where('category', $current->value))
                ->latest('published_at')
                ->paginate(12),
        ]);
    }

    public function show(string $category, string $slug): View|RedirectResponse
    {
        $site = $this->site();
        $current = ArticleCategory::tryFrom($category) ?? abort(404);
        $article = Publication::query()->articles()->published()->with(['image.media', 'seo.ogImage.media'])->where('slug', $slug)->firstOrFail();

        // Moved to another category in SIAKAD: send old links to the new address.
        if ($article->category !== $current) {
            return redirect()->route('site.articles.show', [$article->category, $article->slug], 301);
        }

        return $this->theme->view('articles.show', [
            'seo' => Seo::forContent($site, $article),
            'article' => $article,
            'related' => Publication::query()
                ->articles()
                ->published()
                ->with('image.media')
                ->where('category', $current->value)
                ->whereKeyNot($article->getKey())
                ->latest('published_at')
                ->limit(4)
                ->get(),
        ]);
    }

    protected function site(): Site
    {
        $site = current_site() ?? abort(404);

        abort_unless($site->hasModule('publications'), 404);

        return $site;
    }
}
