<?php

use App\Enums\Role;
use App\Http\Controllers\Admin\UploadBackupChunkController;
use App\Models\AuditLog;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;

beforeEach(function () {
    seedCms();
    $this->storage = sys_get_temp_dir().DIRECTORY_SEPARATOR.'cms-upload-'.Str::random(8);
    File::ensureDirectoryExists($this->storage.'/app/private');
    File::ensureDirectoryExists($this->storage.'/framework/cache');
    $this->originalStorage = $this->app->storagePath();
    $this->app->useStoragePath($this->storage);
    config(['filesystems.disks.local.root' => $this->storage.'/app/private']);
    Storage::forgetDisk('local');
    config(['backup.backup.name' => 'cms-pondok', 'backup.backup.destination.disks' => ['local']]);
    $this->travelTo(now()->setDateTime(2026, 12, 1, 14, 30, 0));
});

afterEach(function () {
    $this->app->useStoragePath($this->originalStorage);
    File::deleteDirectory($this->storage);
});

/**
 * A zip with a database dump, padded with random bytes to the given size.
 */
function uploadableBackup(string $dir, int $padding = 0, bool $withDump = true): string
{
    $path = $dir.'/upload-'.Str::random(6).'.zip';
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    if ($withDump) {
        $zip->addFromString('db-dumps/postgresql-cms.sql.gz', gzencode('SELECT 1;'));
    }
    $zip->addFromString('var/www/cms/shared/storage/app/public/foto.jpg', $padding > 0 ? random_bytes($padding) : 'JPEG');
    $zip->setCompressionName('var/www/cms/shared/storage/app/public/foto.jpg', ZipArchive::CM_STORE);
    $zip->close();

    return $path;
}

/**
 * Post one piece of a file the way the Data page does.
 */
function postPiece(string $file, string $id, int $index, ?int $chunks = null, ?int $size = null, string $name = 'cadangan.zip'): TestResponse
{
    $size ??= filesize($file);
    $chunks ??= max(1, (int) ceil($size / UploadBackupChunkController::CHUNK_SIZE));
    $content = (string) file_get_contents($file, false, null, $index * UploadBackupChunkController::CHUNK_SIZE, UploadBackupChunkController::CHUNK_SIZE);

    return test()->postJson(route('admin.data.upload'), [
        'upload_id' => $id, 'index' => $index, 'chunks' => $chunks, 'size' => $size, 'name' => $name,
        'chunk' => UploadedFile::fake()->createWithContent('chunk', $content),
    ]);
}

test('a backup arrives in pieces, is checked and joins the backups on this server', function () {
    $this->actingAs(cmsUser(Role::Superadmin));
    $file = uploadableBackup($this->storage, padding: 9 * 1024 * 1024);
    $id = (string) Str::uuid();

    postPiece($file, $id, 0)->assertOk()->assertJson(['done' => false]);
    postPiece($file, $id, 1)->assertOk()->assertJson(['done' => true, 'path' => 'cms-pondok/2026-12-01-14-30-00.zip']);

    Storage::disk('local')->assertExists('cms-pondok/2026-12-01-14-30-00.zip');
    expect(md5_file(Storage::disk('local')->path('cms-pondok/2026-12-01-14-30-00.zip')))->toBe(md5_file($file))
        ->and(File::glob($this->storage.'/app/private/chunked-uploads/*.part'))->toBe([])
        ->and(AuditLog::query()->where('event', 'data.backup_uploaded')->sole()->meta)->toMatchArray(['original' => 'cadangan.zip']);

    // A second upload in the same second gets its own name.
    $second = uploadableBackup($this->storage);
    postPiece($second, (string) Str::uuid(), 0)->assertOk()->assertJson(['path' => 'cms-pondok/2026-12-01-14-30-00-2.zip']);
});

test('pieces out of order, incomplete files and non-backups are refused', function () {
    $this->actingAs(cmsUser(Role::Superadmin));
    $file = uploadableBackup($this->storage, padding: 9 * 1024 * 1024);

    postPiece($file, (string) Str::uuid(), 1)->assertUnprocessable()->assertJson(['message' => 'The upload was interrupted. Start it again.']);

    postPiece($file, (string) Str::uuid(), 0, chunks: 1)->assertUnprocessable()->assertJsonFragment(['message' => 'The uploaded file is incomplete. Try again.']);

    $notBackup = uploadableBackup($this->storage, withDump: false);
    postPiece($notBackup, (string) Str::uuid(), 0)->assertUnprocessable()->assertJsonFragment(['message' => 'This is not a backup of this CMS (no database dump inside).']);

    postPiece($notBackup, (string) Str::uuid(), 0, name: 'cadangan.rar')->assertUnprocessable()->assertJsonValidationErrors('name');

    expect(Storage::disk('local')->allFiles('cms-pondok'))->toBe([])
        ->and(File::glob($this->storage.'/app/private/chunked-uploads/*.part'))->toBe([]);
});

test('only users who may restore can upload', function () {
    $this->actingAs(cmsUser(Role::ManagingEditor));

    postPiece(uploadableBackup($this->storage), (string) Str::uuid(), 0)->assertForbidden();
});

test('the data page offers the upload and opens the restore dialog for an uploaded backup', function () {
    $this->actingAs(cmsUser(Role::Superadmin));
    Storage::disk('local')->put('cms-pondok/2026-12-01-14-30-00.zip', 'zip');

    Livewire::test('pages::admin.data')
        ->assertSee(['Restore from a file', 'Upload', 'cms-pondok'])
        ->call('backupUploaded', 'cms-pondok/2026-12-01-14-30-00.zip')
        ->assertSet('restorePath', 'cms-pondok/2026-12-01-14-30-00.zip')
        ->assertSee('Restore 2026-12-01-14-30-00')
        ->call('backupUploaded', '../secrets.zip')
        ->assertNotFound();
});
