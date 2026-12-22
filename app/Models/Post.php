<?php

namespace App\Models;

use App\Concerns\Auditable;
use App\Concerns\BelongsToSite;
use App\Concerns\HasSeo;
use App\Concerns\HasVisibility;
use App\Concerns\HasWorkflow;
use App\Contracts\Reviewable;
use App\Enums\AuthorStatus;
use App\Enums\ContentStatus;
use App\Enums\PostType;
use Database\Factories\PostFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * News item, announcement, article or Rubrik article (by a santri or alumnus).
 *
 * @property string $id
 * @property bool $is_hidden
 * @property string $site_id
 * @property PostType $type
 * @property string|null $category_id
 * @property string|null $author_id
 * @property string|null $author_name
 * @property AuthorStatus|null $author_status
 * @property string|null $author_class
 * @property string $title
 * @property string $slug
 * @property string|null $excerpt
 * @property string|null $body
 * @property string|null $featured_image_id
 * @property bool $is_featured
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
    'site_id', 'type', 'category_id', 'author_id', 'author_name', 'author_status', 'author_class',
    'title', 'slug', 'excerpt', 'body',
    'featured_image_id', 'is_featured', 'publish_at', 'external_source', 'external_id',
])]
class Post extends Model implements Reviewable
{
    /** @use HasFactory<PostFactory> */
    use Auditable, BelongsToSite, HasFactory, HasSeo, HasUuids, HasVisibility, HasWorkflow, SoftDeletes;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'type' => 'news',
        'is_featured' => false,
    ];

    public static function permissionModule(): string
    {
        return 'posts';
    }

    public static function adminEditRoute(): string
    {
        return 'admin.posts.edit';
    }

    public static function contentLabel(): string
    {
        return __('Post');
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => PostType::class,
            'author_status' => AuthorStatus::class,
            'is_featured' => 'boolean',
        ];
    }

    public function isRubrik(): bool
    {
        return $this->type === PostType::Rubrik;
    }

    /**
     * Address of the post on the current site: Rubrik has its own section.
     */
    public function publicUrl(): string
    {
        return route($this->isRubrik() ? 'site.rubrik.show' : 'site.posts.show', $this->slug);
    }

    /**
     * Status of a Rubrik author, e.g. "Santri kelas 2 Wustho" or "Alumni".
     */
    public function authorStatusLabel(): string
    {
        return $this->author_status === AuthorStatus::Santri && $this->author_class
            ? "Santri kelas {$this->author_class}"
            : (string) $this->author_status?->label();
    }

    /**
     * @return BelongsTo<Category, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /**
     * @return BelongsTo<MediaAsset, $this>
     */
    public function featuredImage(): BelongsTo
    {
        return $this->belongsTo(MediaAsset::class, 'featured_image_id');
    }
}
