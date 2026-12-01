<?php

namespace App\Jobs;

use App\Models\Site;
use App\Models\User;
use App\Services\InstagramImports;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Str;
use Throwable;

/**
 * Create the chosen Instagram posts as published news, then remove the
 * staging folder.
 */
class ImportInstagramPosts implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 3600;

    /**
     * @param  array<string, string>  $choices  post key => category id or "new:Name"
     */
    public function __construct(public string $import, public string $siteId, public string $userId, public array $choices) {}

    public function handle(InstagramImports $imports): void
    {
        $imports->setStatus($this->import, ['state' => 'importing']);

        $site = Site::query()->findOrFail($this->siteId);
        $author = User::query()->findOrFail($this->userId);
        $counts = $imports->import($this->import, $site, $author, $this->choices);

        $imports->discard($this->import);
        $imports->setStatus($this->import, ['state' => 'done', 'counts' => $counts, 'site' => $site->name]);
    }

    public function failed(?Throwable $exception): void
    {
        app(InstagramImports::class)->setStatus($this->import, ['state' => 'failed', 'message' => Str::limit((string) $exception?->getMessage(), 400)]);
    }
}
