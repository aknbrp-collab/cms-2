<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Backups;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use ZipArchive;

/**
 * Receive a backup .zip in pieces from the Data page (each piece stays under
 * the server's request limit), then check it and add it to the backups on
 * this server, where it can be restored like any other backup.
 */
class UploadBackupChunkController extends Controller
{
    /** Bytes per piece; the browser uses the same value. */
    public const CHUNK_SIZE = 8 * 1024 * 1024;

    public function __invoke(Request $request, Backups $backups): JsonResponse
    {
        $maxBytes = (int) config('cms.backup_upload_max_mb') * 1024 * 1024;

        $data = $request->validate([
            'upload_id' => ['required', 'uuid'],
            'index' => ['required', 'integer', 'min:0'],
            'chunks' => ['required', 'integer', 'min:1', 'max:'.(int) ceil($maxBytes / self::CHUNK_SIZE)],
            'size' => ['required', 'integer', 'min:1', 'max:'.$maxBytes],
            'name' => ['required', 'string', 'max:255', 'ends_with:.zip,.ZIP'],
            'chunk' => ['required', 'file', 'max:'.(int) ceil(self::CHUNK_SIZE / 1024)],
        ]);

        if (! in_array('local', $backups->disks(), true)) {
            return $this->refuse(__('Uploading needs the backups on this server: add "local" to BACKUP_DISKS.'));
        }

        $dir = storage_path('app/private/backup-uploads');
        $part = $dir.'/'.$data['upload_id'].'.part';
        File::ensureDirectoryExists($dir);

        if ((int) $data['index'] === 0) {
            $this->removeStaleParts($dir);
            File::put($part, '');
        } elseif (! File::exists($part) || $this->expectedIndex($part) !== (int) $data['index']) {
            return $this->refuse(__('The upload was interrupted. Start it again.'));
        }

        File::append($part, (string) file_get_contents($data['chunk']->getRealPath()));

        if ((int) $data['index'] < (int) $data['chunks'] - 1) {
            return response()->json(['done' => false]);
        }

        // Last piece: the whole file must be there and be a CMS backup.
        if (File::size($part) !== (int) $data['size']) {
            File::delete($part);

            return $this->refuse(__('The uploaded file is incomplete. Try again.'));
        }

        if (! $this->isCmsBackup($part)) {
            File::delete($part);

            return $this->refuse(__('This is not a backup of this CMS (no database dump inside).'));
        }

        $path = $this->targetPath($backups->name());
        File::ensureDirectoryExists(dirname(Storage::disk('local')->path($path)));
        File::move($part, Storage::disk('local')->path($path));

        Audit::record('data.backup_uploaded', meta: ['file' => basename($path), 'original' => $data['name'], 'size' => (int) $data['size']]);

        return response()->json(['done' => true, 'path' => $path]);
    }

    /**
     * Pieces arrive in order, so the next index is the size so far divided
     * by the piece size.
     */
    protected function expectedIndex(string $part): int
    {
        return intdiv(File::size($part), self::CHUNK_SIZE);
    }

    protected function isCmsBackup(string $path): bool
    {
        $zip = new ZipArchive;

        if ($zip->open($path) !== true) {
            return false;
        }

        for ($index = 0; $index < $zip->numFiles; $index++) {
            if (str_starts_with(str_replace('\\', '/', (string) $zip->getNameIndex($index)), 'db-dumps/')) {
                $zip->close();

                return true;
            }
        }

        $zip->close();

        return false;
    }

    /**
     * Named like the server's own backups (date and time), so it sorts in
     * the list by when it was uploaded.
     */
    protected function targetPath(string $backupName): string
    {
        $base = $backupName.'/'.now()->format('Y-m-d-H-i-s');
        $path = $base.'.zip';

        for ($suffix = 2; Storage::disk('local')->exists($path); $suffix++) {
            $path = "{$base}-{$suffix}.zip";
        }

        return $path;
    }

    protected function removeStaleParts(string $dir): void
    {
        foreach (File::glob($dir.'/*.part') as $stale) {
            if (File::lastModified($stale) < now()->subDay()->getTimestamp()) {
                File::delete($stale);
            }
        }
    }

    protected function refuse(string $message): JsonResponse
    {
        return response()->json(['message' => $message], 422);
    }
}
