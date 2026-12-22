<?php

namespace App\Http\Controllers\Site;

use App\Http\Controllers\Controller;
use App\Models\Achievement;
use App\Models\Alumnus;
use App\Models\Download;
use App\Models\EducationUnit;
use App\Models\Extracurricular;
use App\Models\Facility;
use App\Models\Journal;
use App\Models\Lecturer;
use App\Models\Organization;
use App\Models\Program;
use App\Models\Publication;
use App\Models\Site;
use App\Models\Testimonial;
use App\Support\Seo;
use App\Support\SiteTheme;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Public pages of the site-specific modules: Pondok facilities, achievements,
 * extracurriculars and downloads; Ma'had lecturers, programs, journals and
 * organizations (and redirects from the old publication repository).
 */
class DirectoryController extends Controller
{
    public function __construct(protected SiteTheme $theme) {}

    public function facilities(): View
    {
        $site = $this->site('facilities');

        return $this->theme->view('facilities', [
            'seo' => Seo::forSite($site, __('Sarana & Prasarana')),
            'facilities' => Facility::query()->published()->with('image.media')->orderBy('sort_order')->get(),
        ]);
    }

    public function extracurriculars(): View
    {
        $site = $this->site('extracurriculars');

        return $this->theme->view('extracurriculars', [
            'seo' => Seo::forSite($site, __('Ekstrakurikuler')),
            'groups' => Extracurricular::query()->published()->with('image.media')->orderBy('sort_order')->get()
                ->groupBy(fn (Extracurricular $item) => $item->category ?: __('Lainnya')),
        ]);
    }

    public function achievements(): View
    {
        $site = $this->site('achievements');

        return $this->theme->view('achievements', [
            'seo' => Seo::forSite($site, __('Prestasi Santri')),
            'achievements' => Achievement::query()->published()->with('image.media')->orderByDesc('achieved_on')->paginate(18),
        ]);
    }

    public function downloads(): View
    {
        $site = $this->site('downloads');
        $other = __('Lainnya');

        return $this->theme->view('downloads', [
            'seo' => Seo::forSite($site, 'Download'),
            'other' => $other,
            // Files without a category come last.
            'groups' => Download::query()
                ->published()
                ->whereHas('file.media')
                ->with('file.media')
                ->orderBy('sort_order')
                ->orderBy('title')
                ->get()
                ->groupBy(fn (Download $item) => $item->category ?: $other)
                ->sortBy(fn ($items, $category) => $category === $other),
        ]);
    }

    /**
     * Send the file under a readable name, from whichever disk holds it.
     */
    public function download(string $id): StreamedResponse
    {
        $this->site('downloads');
        $download = Download::query()->published()->with('file.media')->findOrFail($id);
        $media = $download->file?->file() ?? abort(404);
        $disk = Storage::disk($media->disk);
        $path = $media->getPathRelativeToRoot();

        abort_unless($disk->exists($path), 404);

        return $disk->download($path, $download->fileName());
    }

    public function educationUnits(): View
    {
        $site = $this->site('education_units');

        return $this->theme->view('education-units.index', [
            'seo' => Seo::forSite($site, __('Program Pendidikan')),
            'units' => EducationUnit::query()->published()->with('image.media')->withCount('subjects')->orderBy('sort_order')->orderBy('name')->get(),
        ]);
    }

    public function educationUnit(string $slug): View
    {
        $site = $this->site('education_units');
        $unit = EducationUnit::query()->published()->with(['image.media', 'subjects'])->where('slug', $slug)->firstOrFail();

        return $this->theme->view('education-units.show', [
            'seo' => Seo::forSite($site, $unit->name),
            'unit' => $unit,
            'curriculum' => $unit->curriculum(),
            'others' => EducationUnit::query()->published()->whereKeyNot($unit->id)->orderBy('sort_order')->orderBy('name')->get(['id', 'name', 'slug']),
        ]);
    }

    public function alumni(Request $request): View
    {
        $site = $this->site('alumni');
        $search = trim((string) $request->query('q'));
        $year = (int) $request->query('angkatan');

        return $this->theme->view('alumni.index', [
            'seo' => Seo::forSite($site, __('Data Alumni')),
            'search' => $search,
            'year' => $year ?: null,
            'years' => Alumnus::query()->published()->distinct()->orderByDesc('graduation_year')->pluck('graduation_year'),
            'total' => Alumnus::query()->published()->count(),
            'alumni' => Alumnus::query()
                ->published()
                ->when($search !== '', fn ($query) => $query->where(fn ($query) => $query
                    ->whereLike('name', "%{$search}%")
                    ->orWhereLike('city', "%{$search}%")))
                ->when($year > 0, fn ($query) => $query->where('graduation_year', $year))
                ->orderByDesc('graduation_year')
                ->orderBy('name')
                ->paginate(30)
                ->withQueryString(),
        ]);
    }

    public function testimonials(): View
    {
        $site = $this->site('testimonials');

        return $this->theme->view('alumni.testimonials', [
            'seo' => Seo::forSite($site, __('Testimoni Alumni')),
            'testimonials' => Testimonial::query()->published()->with('photo.media')->orderBy('sort_order')->latest()->get(),
        ]);
    }

    public function lecturers(Request $request): View
    {
        $site = $this->site('lecturers');
        $search = trim((string) $request->query('q'));

        return $this->theme->view('lecturers.index', [
            'seo' => Seo::forSite($site, __('Direktori Dosen')),
            'search' => $search,
            'lecturers' => Lecturer::query()
                ->published()
                ->with('photo.media')
                ->when($search !== '', fn ($query) => $query->where(fn ($query) => $query
                    ->whereLike('name', "%{$search}%")
                    ->orWhereLike('expertise', "%{$search}%")))
                ->orderBy('sort_order')
                ->orderBy('name')
                ->paginate(24)
                ->withQueryString(),
        ]);
    }

    public function lecturer(string $slug): View
    {
        $site = $this->site('lecturers');
        $lecturer = Lecturer::query()->published()->with('photo.media')->where('slug', $slug)->firstOrFail();

        return $this->theme->view('lecturers.show', [
            'seo' => Seo::forSite($site, $lecturer->name),
            'lecturer' => $lecturer,
            'articles' => $site->hasModule('publications')
                ? Publication::query()->articles()->published()->whereLike('authors', '%'.$this->surname($lecturer->name).'%')->latest('published_at')->limit(10)->get()
                : collect(),
        ]);
    }

    public function programs(): View
    {
        $site = $this->site('programs');

        return $this->theme->view('programs.index', [
            'seo' => Seo::forSite($site, __('Program Takhassus')),
            'programs' => Program::query()->published()->with('image.media')->withCount('courses')->orderBy('sort_order')->get(),
        ]);
    }

    public function program(string $slug): View
    {
        $site = $this->site('programs');
        $program = Program::query()->published()->with(['image.media', 'courses'])->where('slug', $slug)->firstOrFail();

        return $this->theme->view('programs.show', [
            'seo' => Seo::forSite($site, $program->name),
            'program' => $program,
            'semesters' => $program->courses->groupBy('semester')->sortKeys(),
        ]);
    }

    /**
     * The publication repository was replaced by the Artikel section
     * (SIAKAD contract 1.3): old links go there.
     */
    public function publications(): RedirectResponse
    {
        $this->site('publications');

        return redirect()->route('site.articles.index', status: 301);
    }

    /**
     * An article's old address goes to its Artikel page; anything else to the
     * Artikel section.
     */
    public function publication(string $slug): RedirectResponse
    {
        $this->site('publications');
        $article = Publication::query()->articles()->published()->where('slug', $slug)->first();

        return $article
            ? redirect()->route('site.articles.show', [$article->category, $article->slug], 301)
            : redirect()->route('site.articles.index', status: 301);
    }

    public function journals(): View
    {
        $site = $this->site('journals');

        return $this->theme->view('journals.index', [
            'seo' => Seo::forSite($site, __('Jurnal Ilmiah')),
            'journals' => Journal::query()->published()->orderBy('sort_order')->get(),
        ]);
    }

    /**
     * Journals have no page of their own: old links go to the journal's
     * website, or back to the list when none is set.
     */
    public function journal(string $slug): RedirectResponse
    {
        $this->site('journals');
        $journal = Journal::query()->published()->where('slug', $slug)->firstOrFail();

        return $journal->url
            ? redirect()->away($journal->url, 301)
            : redirect()->route('site.journals.index', status: 301);
    }

    public function organizations(): View
    {
        $site = $this->site('organizations');

        return $this->theme->view('organizations', [
            'seo' => Seo::forSite($site, __('Organisasi Mahasantri')),
            'organizations' => Organization::query()->published()->with('logo.media')->orderBy('sort_order')->get(),
        ]);
    }

    /**
     * Last word of a name without academic titles, used to match author lists.
     */
    protected function surname(string $name): string
    {
        $withoutTitles = trim((string) preg_replace('/,.*$/', '', $name));
        $words = preg_split('/\s+/', $withoutTitles) ?: [];

        return (string) end($words);
    }

    protected function site(string $module): Site
    {
        $site = current_site() ?? abort(404);

        abort_unless($site->hasModule($module), 404);

        return $site;
    }
}
