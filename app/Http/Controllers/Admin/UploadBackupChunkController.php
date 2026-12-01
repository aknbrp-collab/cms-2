<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Backups;
use App\Support\Audit;
use App\Support\ChunkedUpload;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use ZipArchive;

/**
 * Receive a backup .zip in pieces from the Data page, then check it and add
 * it to the backups on this server, where it can be restored like any other.
 */
class UploadBackupChunkController extends Controller
{
    /** Kept for the view and tests; same value as ChunkedUpload. */
    public const CHUNK_SIZE = ChunkedUpload::CHUNK_SIZE;

    public function __invoke(Request $request, Backups $backups): JsonResponse
    {
        if (! in_array('local', $backups->disks(), true)) {
            return ChunkedUpload::refuse(__('Uploading needs the backups on this server: add "local" to BACKUP_DISKS.'));
        }

        $result = ChunkedUpload::receive($request, (int) config('cms.backup_upload_max_mb') * 1024 * 1024);

        if ($result instanceof JsonResponse) {
            return $result;
        }

        if (! $this->isCmsBackup($result)) {
            File::delete($result);

            return ChunkedUpload::refuse(__('This is not a backup of this CMS (no database dump inside).'));
        }

        $path = $this->targetPath($backups->name());
        File::ensureDirectoryExists(dirname(Storage::disk('local')->path($path)));
        File::move($result, Storage::disk('local')->path($path));

        Audit::record('data.backup_uploaded', meta: ['file' => basename($path), 'original' => $request->string('name')->toString(), 'size' => $request->integer('size')]);

        return response()->json(['done' => true, 'path' => $path]);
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
}
