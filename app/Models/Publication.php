<?php

namespace App\Models;

use App\Concerns\Auditable;
use App\Concerns\BelongsToSite;
use App\Concerns\HasSeo;
use App\Concerns\HasVisibility;
use App\Concerns\HasWorkflow;
use App\Contracts\Reviewable;
use App\Enums\ArticleCategory;
use App\Enums\ContentStatus;
use App\Enums\PublicationType;
use Database\Factories\PublicationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * An item in the research repository: article, journal article, Bahtsul
 * Masail decision, thesis or book. May come from SIAKAD (external_id).
 *
 * @property string $id
 * @property bool $is_hidden
 * @property string $site_id
 * @property string|null $author_id
 * @property PublicationType $type
 * @property ArticleCategory|null $category
 * @property string $title
 * @property string $slug
 * @property string $authors
 * @property string|null $abstract
 * @property string|null $body
 * @property int $year
 * @property string|null $journal_id
 * @property string|null $volume
 * @property string|null $issue
 * @property string|null $pages
 * @property string|null $doi
 * @property string|null $keywords
 * @property string|null $file_id
 * @property string|null $image_id
 * @property string|null $image_caption
 * @property string|null $external_url
 * @property ContentStatus $status
 * @property Carbon|null $submitted_at
 * @property string|null $reviewed_by
 * @property Carbon|null $reviewed_at
 * @property string|null $review_note
 * @property Carbon|null $publish_at
 * @property Carbon|null $published_at
 * @property string|null $external_source
 * @property string|null $external_id
 * @property Carbon|null $deleted_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable([
    'site_id', 'author_id', 'type', 'category', 'title', 'slug', 'authors', 'abstract', 'body', 'year', 'journal_id',
    'volume', 'issue', 'pages', 'doi', 'keywords', 'file_id', 'image_id', 'image_caption', 'external_url', 'publish_at',
    'external_source', 'external_id',
])]
class Publication extends Model implements Reviewable
{
    /** @use HasFactory<PublicationFactory> */
    use Auditable, BelongsToSite, HasFactory, HasSeo, HasUuids, HasVisibility, HasWorkflow, SoftDeletes;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'type' => 'research',
    ];

    public static function permissionModule(): string
    {
        return 'publications';
    }

    public static function contentLabel(): string
    {
        return __('Publication');
    }

    public static function adminEditRoute(): string
    {
        return 'admin.publications.edit';
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => PublicationType::class,
            'category' => ArticleCategory::class,
            'year' => 'integer',
        ];
    }

    /**
     * Whether this is an article written in SIAKAD (contract 1.3), shown in
     * the Artikel section rather than with the other publications.
     */
    public function isArticle(): bool
    {
        return $this->type === PublicationType::Article && $this->category !== null;
    }

    /**
     * Articles written in SIAKAD (the Artikel section).
     *
     * @param  Builder<self>  $query
     */
    public function scopeArticles(Builder $query): void
    {
        $query->where($query->qualifyColumn('type'), PublicationType::Article->value)->whereNotNull($query->qualifyColumn('category'));
    }

    /**
     * Everything except those articles (the publication repository).
     *
     * @param  Builder<self>  $query
     */
    public function scopeWithoutArticles(Builder $query): void
    {
        $query->where($query->qualifyColumn('type'), '!=', PublicationType::Article->value);
    }

    /**
     * Path of the public page on the site, e.g. "artikel/kajian-hadits/sanad-dan-matan".
     */
    public function publicPath(): string
    {
        return $this->isArticle()
            ? 'artikel/'.$this->category?->value.'/'.$this->slug
            : 'publikasi/'.$this->slug;
    }

    /**
     * @return BelongsTo<Journal, $this>
     */
    public function journal(): BelongsTo
    {
        return $this->belongsTo(Journal::class);
    }

    /**
     * @return BelongsTo<MediaAsset, $this>
     */
    public function file(): BelongsTo
    {
        return $this->belongsTo(MediaAsset::class, 'file_id');
    }

    /**
     * @return BelongsTo<MediaAsset, $this>
     */
    public function image(): BelongsTo
    {
        return $this->belongsTo(MediaAsset::class, 'image_id');
    }

    /**
     * Short citation, e.g. "Al-Ahkam, Vol. 12 No. 1 (2024), 1-20".
     */
    public function citation(): string
    {
        $parts = array_filter([
            $this->journal?->name,
            $this->volume ? "Vol. {$this->volume}" : null,
            $this->issue ? "No. {$this->issue}" : null,
        ]);

        $citation = implode(', ', $parts);
        $citation .= ($citation !== '' ? ' ' : '')."({$this->year})";

        return $this->pages ? "{$citation}, {$this->pages}" : $citation;
    }
}
