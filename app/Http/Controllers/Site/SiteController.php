<?php

namespace App\Http\Controllers\Site;

use App\Enums\GalleryType;
use App\Enums\PostType;
use App\Http\Controllers\Controller;
use App\Models\Achievement;
use App\Models\AdmissionPeriod;
use App\Models\Category;
use App\Models\Event;
use App\Models\GalleryItem;
use App\Models\HeroSlide;
use App\Models\Leader;
use App\Models\LegalQuestion;
use App\Models\Page;
use App\Models\Post;
use App\Models\Program;
use App\Models\Publication;
use App\Models\Site;
use App\Support\Seo;
use App\Support\SiteTheme;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;

/**
 * Public pages of the current site (resolved by App\Http\Middleware\ResolveSite).
 *
 * Content is looked up here rather than with route model binding because
 * bindings resolve before the site middleware runs.
 */
class SiteController extends Controller
{
    public function __construct(protected SiteTheme $theme) {}

    public function home(): View
    {
        $site = $this->site();
        $latest = $this->postsQuery()->limit(7)->get();

        return $this->theme->view('home', [
            'seo' => Seo::forSite($site),
            'featured' => $this->postsQuery()->where('is_featured', true)->first() ?? $latest->first(),
            'latest' => $latest,
            'announcements' => $this->postsQuery()->where('type', PostType::Announcement->value)->limit(5)->get(),
            'homeCategories' => Category::query()
                ->visible()
                ->where('show_on_home', true)
                ->orderBy('home_order')
                ->get()
                ->each(fn (Category $category) => $category->setRelation(
                    'posts',
                    $this->postsQuery()->where('category_id', $category->id)->limit(4)->get(),
                ))
                ->filter(fn (Category $category) => $category->posts->isNotEmpty()),
            'events' => $site->hasModule('events')
                ? Event::query()->published()->upcoming()->orderBy('starts_at')->limit(3)->get()
                : collect(),
            'videos' => $site->hasModule('galleries')
                ? GalleryItem::query()
                    ->whereNotNull('video_url')
                    ->whereHas('gallery', fn (Builder $query) => $query->published()->where('type', GalleryType::Video->value))
                    ->with('gallery')
                    ->latest()
                    ->limit(3)
                    ->get()
                : collect(),
            'leaders' => $site->hasModule('leaders')
                ? Leader::query()->published()->with('photo.media')->orderBy('sort_order')->limit(3)->get()
                : collect(),
            'admission' => $site->hasModule('admissions')
                ? AdmissionPeriod::query()->open()->orderBy('closes_on')->first()
                : null,
            'achievements' => $site->hasModule('achievements')
                ? Achievement::query()->published()->with('image.media')->orderByDesc('achieved_on')->limit(4)->get()
                : collect(),
            'programs' => $site->hasModule('programs')
                ? Program::query()->published()->orderBy('sort_order')->limit(3)->get()
                : collect(),
            'legalQuestions' => $site->hasModule('legal_questions')
                ? LegalQuestion::query()->published()->latest('published_at')->limit(3)->get()
                : collect(),
            'slides' => $site->hasModule('hero_slides')
                ? HeroSlide::query()->active()->with('image.media')->get()->filter(fn (HeroSlide $slide) => $slide->image !== null)->values()
                : collect(),
            'articles' => $site->hasModule('publications')
                ? Publication::query()->articles()->published()->with('image.media')->latest('published_at')->limit(3)->get()
                : collect(),
        ]);
    }

    public function posts(?PostType $type = null): View
    {
        $site = $this->site();
        $title = $type === PostType::Announcement ? __('Pengumuman') : __('Berita & Artikel');

        return $this->theme->view('posts.index', [
            'seo' => Seo::forSite($site, $title),
            'title' => $title,
            'posts' => $this->postsQuery()
                ->when(
                    $type === PostType::Announcement,
                    fn (Builder $query) => $query->where('type', PostType::Announcement->value),
                    fn (Builder $query) => $query->where('type', '!=', PostType::Announcement->value),
                )
                ->paginate(12),
        ]);
    }

    public function announcements(): View
    {
        return $this->posts(PostType::Announcement);
    }

    /**
     * Articles by santri and alumni.
     */
    public function rubrik(): View
    {
        $site = $this->site();
        abort_unless($site->hasModule('rubrik'), 404);

        return $this->theme->view('posts.index', [
            'seo' => Seo::forSite($site, 'Rubrik'),
            'title' => 'Rubrik',
            'description' => __('Tulisan karya santri dan alumni.'),
            'posts' => $this->postsQuery(rubrik: true)->paginate(12),
        ]);
    }

    public function category(string $slug): View|RedirectResponse
    {
        $site = $this->site();
        $category = Category::query()->visible()->where('slug', $slug)->first();

        // Rubrik replaced the "Kolom Alumni" category.
        if ($category === null && $slug === 'kolom-alumni' && $site->hasModule('rubrik')) {
            return redirect()->route('site.rubrik.index', status: 301);
        }

        abort_if($category === null, 404);

        return $this->theme->view('posts.index', [
            'seo' => Seo::forSite($site, $category->name),
            'title' => $category->name,
            'description' => $category->description,
            'posts' => $this->postsQuery()->where('category_id', $category->id)->paginate(12),
        ]);
    }

    public function post(string $slug): View|RedirectResponse
    {
        $post = $this->findPost($slug);

        // Former "Kolom Alumni" posts were news before.
        if ($post->isRubrik()) {
            abort_unless($this->site()->hasModule('rubrik'), 404);

            return redirect($post->publicUrl(), 301);
        }

        return $this->showPost($post);
    }

    public function rubrikArticle(string $slug): View
    {
        abort_unless($this->site()->hasModule('rubrik'), 404);
        $post = $this->findPost($slug);
        abort_unless($post->isRubrik(), 404);

        return $this->showPost($post);
    }

    protected function findPost(string $slug): Post
    {
        return Post::query()->published()->with(['category', 'author', 'featuredImage.media', 'seo.ogImage.media'])->where('slug', $slug)->firstOrFail();
    }

    protected function showPost(Post $post): View
    {
        $site = $this->site();

        return $this->theme->view('posts.show', [
            'seo' => Seo::forContent($site, $post),
            'post' => $post,
            'related' => $this->postsQuery(rubrik: $post->isRubrik())
                ->whereKeyNot($post->id)
                ->when($post->category_id, fn (Builder $query, string $categoryId) => $query->where('category_id', $categoryId))
                ->limit(3)
                ->get(),
        ]);
    }

    public function page(string $slug): View
    {
        $site = $this->site();
        $page = Page::query()->published()->with(['parent', 'seo.ogImage.media'])->where('slug', $slug)->firstOrFail();

        return $this->theme->view('page', [
            'seo' => Seo::forContent($site, $page),
            'page' => $page,
            'siblings' => Page::query()
                ->published()
                ->where('parent_id', $page->parent_id ?? $page->id)
                ->orderBy('sort_order')
                ->get(['id', 'title', 'slug', 'parent_id']),
        ]);
    }

    /**
     * Published posts of the site, newest first, with what cards need.
     * Rubrik articles are never mixed with the others.
     *
     * @return Builder<Post>
     */
    protected function postsQuery(bool $rubrik = false): Builder
    {
        return Post::query()
            ->published()
            ->where('type', $rubrik ? '=' : '!=', PostType::Rubrik->value)
            ->with(['category', 'featuredImage.media'])
            ->latest('published_at');
    }

    protected function site(): Site
    {
        return current_site() ?? abort(404);
    }
}
