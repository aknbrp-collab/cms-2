<?php

namespace App\Models;

use App\Concerns\Auditable;
use App\Concerns\BelongsToSite;
use App\Concerns\HasPublishToggle;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Number;
use Illuminate\Support\Str;

/**
 * A PDF or Word file visitors can download, e.g. a form or brochure.
 *
 * @property string $id
 * @property string $site_id
 * @property string $title
 * @property string|null $description
 * @property string|null $category
 * @property string|null $file_id
 * @property int $sort_order
 * @property bool $is_published
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['site_id', 'title', 'description', 'category', 'file_id', 'sort_order'])]
class Download extends Model
{
    use Auditable, BelongsToSite, HasPublishToggle, HasUuids;

    public const EXTENSIONS = ['pdf', 'doc', 'docx'];

    /**
     * @return BelongsTo<MediaAsset, $this>
     */
    public function file(): BelongsTo
    {
        return $this->belongsTo(MediaAsset::class, 'file_id');
    }

    public function extension(): string
    {
        return Str::lower(pathinfo((string) $this->file?->file()?->file_name, PATHINFO_EXTENSION));
    }

    /**
     * Type and size of the file, e.g. "PDF · 1.2 MB".
     */
    public function fileLabel(): string
    {
        $media = $this->file?->file();

        return $media === null
            ? ''
            : ($this->extension() === 'pdf' ? 'PDF' : 'Word').' · '.Number::fileSize($media->size, maxPrecision: 1);
    }

    /**
     * Name the visitor's browser saves the file under.
     */
    public function fileName(): string
    {
        return (Str::slug($this->title) ?: 'berkas').'.'.$this->extension();
    }
}
