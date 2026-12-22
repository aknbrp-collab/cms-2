<?php

namespace App\Services\Standby;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\File;

/**
 * Result of the last sync of a standby copy, kept in a file because the
 * database is replaced by the sync.
 *
 * Keys: state ("running", "ok", "warning" or "failed"), message, backup (file
 * the copy was made from), synced_at, checked_at.
 */
class StandbyStatus
{
    public function path(): string
    {
        return storage_path('app/standby-status.json');
    }

    /**
     * @return array<string, mixed>
     */
    public function get(): array
    {
        $status = File::exists($this->path()) ? json_decode((string) File::get($this->path()), true) : null;

        return is_array($status) ? $status : [];
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    public function update(array $changes): void
    {
        File::put($this->path(), (string) json_encode([...$this->get(), ...$changes, 'checked_at' => now()->toIso8601String()]));
    }

    /**
     * When the data in this copy was backed up on the live server.
     */
    public function dataFrom(): ?CarbonImmutable
    {
        return isset($this->get()['backup']) ? StandbySync::backupDate((string) $this->get()['backup']) : null;
    }
}
