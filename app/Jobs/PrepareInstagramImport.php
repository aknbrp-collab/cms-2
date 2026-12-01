<?php

namespace App\Jobs;

use App\Services\InstagramImports;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Str;
use Throwable;

/**
 * Unpack an uploaded Instagram export: read its posts and copy the photos
 * out, so the Data page can show the preview.
 */
class PrepareInstagramImport implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 1800;

    public function __construct(public string $import) {}

    public function handle(InstagramImports $imports): void
    {
        $imports->setStatus($this->import, ['state' => 'preparing']);

        try {
            $imports->prepare($this->import);
        } catch (Throwable $exception) {
            $imports->setStatus($this->import, ['state' => 'failed', 'message' => Str::limit($exception->getMessage(), 400)]);

            return;
        }

        $imports->setStatus($this->import, ['state' => 'ready']);
    }

    public function failed(?Throwable $exception): void
    {
        app(InstagramImports::class)->setStatus($this->import, ['state' => 'failed', 'message' => Str::limit((string) $exception?->getMessage(), 400)]);
    }
}
