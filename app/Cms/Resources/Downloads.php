<?php

namespace App\Cms\Resources;

use App\Cms\AdminResource;
use App\Cms\Field;
use App\Models\Download;
use Illuminate\Database\Eloquent\Model;

class Downloads extends AdminResource
{
    public function key(): string
    {
        return 'downloads';
    }

    public function model(): string
    {
        return Download::class;
    }

    public function label(): string
    {
        return __('Downloads');
    }

    public function singularLabel(): string
    {
        return __('Downloadable file');
    }

    public function description(): string
    {
        return __('PDF and Word files visitors can download from the website.');
    }

    public function icon(): string
    {
        return 'folder-arrow-down';
    }

    public function titleField(): string
    {
        return 'title';
    }

    public function searchColumns(): array
    {
        return ['title', 'category'];
    }

    public function fields(): array
    {
        return [
            Field::text('title', __('Title'), required: true),
            Field::text('category', __('Category'), help: __('Files with the same category are listed together, e.g. Formulir.'), max: 100),
            Field::document('file_id', __('File'), Download::EXTENSIONS, help: __('PDF or Word, at most 12 MB.')),
            Field::number('sort_order', __('Order')),
            Field::textarea('description', __('Description')),
        ];
    }

    public function subtitle(Model $item): ?string
    {
        return $item instanceof Download
            ? implode(' · ', array_filter([$item->category, $item->fileLabel() ?: __('No file')]))
            : null;
    }

    public function with(): array
    {
        return ['file.media'];
    }
}
