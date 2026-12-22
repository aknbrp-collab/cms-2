<?php

namespace App\Services\Standby;

use App\Services\Backups;
use App\Services\Restore\BackupRestorer;
use App\Services\Restore\RestoreStatus;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Number;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Keeps a standby copy up to date: fetches the newest backup of the live
 * server with rsync over SSH (a key that can only read the backup folder)
 * and restores it here. The archives stay in this server's backup folder, so
 * they also serve as off-site backups.
 *
 * A failure before the restore leaves the copy as it was; the database is
 * replaced in one transaction.
 */
class StandbySync
{
    /** Backups run nightly; an older newest backup means they stopped. */
    public const STALE_HOURS = 36;

    private const NAME = '/\d{4}-\d{2}-\d{2}-\d{2}-\d{2}-\d{2}\.zip/';

    public function __construct(
        protected BackupRestorer $restorer,
        protected RestoreStatus $restoreStatus,
        protected StandbyStatus $status,
        protected Backups $backups,
    ) {}

    /**
     * Returns the resulting state: "ok", "warning" or "failed".
     */
    public function run(bool $force = false): string
    {
        $previous = $this->status->get();
        $this->status->update(['state' => 'running', 'message' => null]);

        try {
            ['name' => $name, 'size' => $size] = $this->newest();
            $current = ($previous['backup'] ?? null) === $name && in_array($previous['state'] ?? null, ['ok', 'warning'], true);

            if ($force || ! $current) {
                $this->restore($this->fetch($name, $size), $name);
                $this->prune();
                $this->status->update(['backup' => $name, 'synced_at' => now()->toIso8601String()]);
            }

            $warning = $this->warning($name);
            $this->status->update(['state' => $warning === null ? 'ok' : 'warning', 'message' => $warning]);
        } catch (Throwable $exception) {
            $this->status->update(['state' => 'failed', 'message' => Str::limit($exception->getMessage(), 700)]);
        }

        return (string) $this->status->get()['state'];
    }

    /**
     * Time a backup was made, from its file name.
     */
    public static function backupDate(string $name): ?CarbonImmutable
    {
        return preg_match(self::NAME, $name) === 1
            ? (CarbonImmutable::createFromFormat('Y-m-d-H-i-s', basename($name, '.zip')) ?: null)
            : null;
    }

    /**
     * Folder the archives are kept in: the one the Data page lists.
     */
    public function directory(): string
    {
        return storage_path('app/private/'.$this->backups->name());
    }

    /**
     * The newest backup on the live server.
     *
     * @return array{name: string, size: int}
     */
    protected function newest(): array
    {
        $backups = [];

        foreach (explode("\n", $this->rsync(['--list-only', $this->remote('./')], 120)) as $line) {
            // -rw-r--r--    123,456 2026/12/22 02:00:05 2026-12-22-02-00-05.zip
            if (preg_match('/^-\S+\s+([\d,.]+)\s.*\s(\d{4}(?:-\d{2}){5}\.zip)$/', trim($line), $match)) {
                $backups[$match[2]] = (int) str_replace([',', '.'], '', $match[1]);
            }
        }

        if ($backups === []) {
            throw new RuntimeException(__('The live server has no backups yet.'));
        }

        krsort($backups);

        return ['name' => (string) array_key_first($backups), 'size' => (int) reset($backups)];
    }

    /**
     * Copy the archive here; an interrupted copy is continued next time.
     */
    protected function fetch(string $name, int $size): string
    {
        File::ensureDirectoryExists($this->directory());
        $path = $this->directory().'/'.$name;

        // The archive, its unpacked files and the database dump.
        $needed = $size * 3;
        $free = (int) disk_free_space($this->directory());

        if ($free < $needed) {
            throw new RuntimeException(__('Not enough free space: :free left, about :needed needed.', ['free' => Number::fileSize($free), 'needed' => Number::fileSize($needed)]));
        }

        $this->rsync(['--times', '--partial-dir=.rsync-partial', $this->remote($name), $this->directory().'/'], 4 * 3600);

        if (! File::isFile($path)) {
            throw new RuntimeException(__('The backup could not be copied from the live server: :error', ['error' => $name]));
        }

        return $path;
    }

    protected function restore(string $archive, string $name): void
    {
        if (! $this->restorer->run($archive, $name, backupFirst: false, actor: 'standby', mirror: true)) {
            throw new RuntimeException((string) ($this->restoreStatus->get()['message'] ?? 'Restore failed.'));
        }

        // The code here may be newer than the data of last night.
        if (Artisan::call('migrate', ['--force' => true]) !== 0) {
            throw new RuntimeException(Str::limit(trim(Artisan::output()), 500));
        }
    }

    /**
     * Keep the newest archives only.
     */
    protected function prune(): void
    {
        collect(File::files($this->directory()))
            ->filter(fn ($file) => self::backupDate($file->getFilename()) !== null)
            ->sortByDesc(fn ($file) => $file->getFilename())
            ->skip(max(1, (int) config('cms.standby.keep')))
            ->each(fn ($file) => File::delete($file->getPathname()));
    }

    /**
     * A problem that does not stop the sync but needs someone to look.
     */
    protected function warning(string $name): ?string
    {
        if (self::backupDate($name)?->lt(now()->subHours(self::STALE_HOURS))) {
            return __('The newest backup on the live server is more than a day old. Check the backups there.');
        }

        $migrator = app('migrator');
        $known = array_keys($migrator->getMigrationFiles([...$migrator->paths(), database_path('migrations')]));

        if (DB::table('migrations')->whereNotIn('migration', $known)->exists()) {
            return __('The live server runs a newer version of the CMS. Deploy the same version on this copy.');
        }

        return null;
    }

    protected function remote(string $path): string
    {
        return config('cms.standby.user').'@'.config('cms.standby.host').':'.$path;
    }

    /**
     * @param  list<string>  $arguments
     */
    protected function rsync(array $arguments, int $timeout): string
    {
        if (blank(config('cms.standby.host'))) {
            throw new RuntimeException(__('CMS_STANDBY_HOST is not set.'));
        }

        $ssh = implode(' ', [
            'ssh', '-i', config('cms.standby.key'), '-p', (int) config('cms.standby.port'),
            '-o', 'BatchMode=yes', '-o', 'ConnectTimeout=20', '-o', 'StrictHostKeyChecking=accept-new',
        ]);
        $result = Process::timeout($timeout)->run(['rsync', '--timeout=300', '-e', $ssh, ...$arguments]);

        if ($result->failed()) {
            throw new RuntimeException(__('The backup could not be copied from the live server: :error', ['error' => Str::limit(trim($result->errorOutput() ?: $result->output()), 400)]));
        }

        return $result->output();
    }
}
