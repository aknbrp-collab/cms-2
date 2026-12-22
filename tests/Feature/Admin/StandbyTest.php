<?php

use App\Enums\Role;
use App\Enums\SiteKey;
use App\Models\Site;
use App\Services\Restore\PostgresLoader;
use App\Services\Standby\StandbyStatus;
use App\Support\Standby;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

/*
 * Standby copy (docs/standby.md): fetched and restored every night, and
 * silent towards the outside.
 */

beforeEach(function () {
    seedCms();

    // A throwaway storage folder: the sync writes into and deletes from storage/app.
    $this->storage = sys_get_temp_dir().DIRECTORY_SEPARATOR.'cms-standby-'.Str::random(8);
    File::ensureDirectoryExists($this->storage.'/app/public');
    File::ensureDirectoryExists($this->storage.'/framework/cache');
    $this->originalStorage = $this->app->storagePath();
    $this->app->useStoragePath($this->storage);

    config([
        'cms.standby.enabled' => true, 'cms.standby.host' => 'vps.example', 'cms.standby.keep' => 2,
        'backup.backup.name' => 'cms-pondok', 'backup.backup.password' => 'rahasia',
    ]);
    $this->loader = new class extends PostgresLoader
    {
        public int $loads = 0;

        public bool $fail = false;

        public function check(): array
        {
            return ['ok' => true, 'message' => 'psql 17'];
        }

        public function load(string $sqlFile): array
        {
            $this->loads++;

            return ['ok' => ! $this->fail, 'message' => $this->fail ? 'ERROR: broken dump' : ''];
        }
    };
    $this->app->instance(PostgresLoader::class, $this->loader);
    $this->travelTo('2026-12-22 03:00:00');
    $this->remote = [];
    Process::fake(function (PendingProcess $process) {
        $command = (array) $process->command;

        if (in_array('--list-only', $command, true)) {
            $lines = ['drwxr-x---          4,096 2026/12/22 02:00:09 .'];
            foreach ($this->remote as $name => $entries) {
                $lines[] = "-rw-r--r--          1,234 2026/12/22 02:00:09 {$name}";
            }

            return Process::result(implode("\n", $lines));
        }

        $name = Str::after($command[count($command) - 2], ':');
        $zip = new ZipArchive;
        $zip->open(end($command).$name, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        foreach (['db-dumps/postgresql-cms.sql.gz' => gzencode('SELECT 1;'), ...$this->remote[$name]] as $entry => $content) {
            $zip->addFromString($entry, $content);
            $zip->setMtimeName($entry, strtotime('2026-12-01 10:00:00'));
            $zip->setEncryptionName($entry, ZipArchive::EM_AES_256, 'rahasia');
        }
        $zip->close();

        return Process::result('');
    });
});

afterEach(function () {
    $this->app->useStoragePath($this->originalStorage);
    File::deleteDirectory($this->storage);
});

const UPLOADS = 'var/www/cms/shared/storage/app/';

test('the newest backup is fetched and restored, once', function () {
    $this->remote = [
        '2026-12-21-02-00-00.zip' => [UPLOADS.'public/1/lama.jpg' => 'OLD'],
        '2026-12-22-02-00-00.zip' => [UPLOADS.'public/1/foto.jpg' => 'JPEG'],
    ];

    $this->artisan('cms:standby-sync')->assertSuccessful();

    expect(File::get(storage_path('app/public/1/foto.jpg')))->toBe('JPEG')
        ->and(File::exists(storage_path('app/private/cms-pondok/2026-12-22-02-00-00.zip')))->toBeTrue()
        ->and(app(StandbyStatus::class)->get())->toMatchArray(['state' => 'ok', 'backup' => '2026-12-22-02-00-00.zip'])
        ->and(app(StandbyStatus::class)->dataFrom()?->format('Y-m-d H:i'))->toBe('2026-12-22 02:00')
        ->and($this->app->isDownForMaintenance())->toBeFalse();
    Process::assertRan(fn (PendingProcess $process) => in_array('cms-standby@vps.example:2026-12-22-02-00-00.zip', (array) $process->command, true));

    $this->artisan('cms:standby-sync')->assertSuccessful();
    expect($this->loader->loads)->toBe(1);
    $this->artisan('cms:standby-sync', ['--force' => true])->assertSuccessful();
    expect($this->loader->loads)->toBe(2);
});

test('uploads are mirrored: unchanged files stay, removed ones go, old archives are pruned', function () {
    foreach (['20', '21', '22'] as $day) {
        $this->remote = ["2026-12-{$day}-02-00-00.zip" => [
            UPLOADS.'public/1/tetap.jpg' => 'SAME',
            ...($day === '22' ? [UPLOADS.'public/3/baru.jpg' => 'NEW'] : [UPLOADS.'private/admissions/kk.pdf' => '%PDF']),
        ]];
        $this->travelTo("2026-12-{$day} 03:00:00");
        // Same size and time but other content shows whether it is written again.
        if ($day === '22') {
            File::put(storage_path('app/public/1/tetap.jpg'), 'KEPT');
            touch(storage_path('app/public/1/tetap.jpg'), strtotime('2026-12-01 10:00:00'));
        }
        $this->artisan('cms:standby-sync')->assertSuccessful();
    }

    expect(File::get(storage_path('app/public/1/tetap.jpg')))->toBe('KEPT')
        ->and(File::get(storage_path('app/public/3/baru.jpg')))->toBe('NEW')
        ->and(File::exists(storage_path('app/private/admissions/kk.pdf')))->toBeFalse()
        ->and(collect(File::files(storage_path('app/private/cms-pondok')))->map->getFilename()->all())
        ->toBe(['2026-12-21-02-00-00.zip', '2026-12-22-02-00-00.zip']);
});

test('a failed sync keeps the previous copy and is tried again', function () {
    $this->remote = ['2026-12-21-02-00-00.zip' => [UPLOADS.'public/1/foto.jpg' => 'JPEG']];
    $this->artisan('cms:standby-sync');

    $this->remote = ['2026-12-22-02-00-00.zip' => [UPLOADS.'public/2/lain.jpg' => 'OTHER']];
    $this->loader->fail = true;
    $this->artisan('cms:standby-sync')->assertFailed();

    expect(app(StandbyStatus::class)->get())->toMatchArray(['state' => 'failed', 'backup' => '2026-12-21-02-00-00.zip'])
        ->and(app(StandbyStatus::class)->get()['message'])->toContain('broken dump')
        ->and(File::exists(storage_path('app/public/1/foto.jpg')))->toBeTrue()
        ->and(File::exists(storage_path('app/public/2/lain.jpg')))->toBeFalse();

    $this->loader->fail = false;
    $this->artisan('cms:standby-sync')->assertSuccessful();
    expect(File::exists(storage_path('app/public/2/lain.jpg')))->toBeTrue();
});

test('old backups and a newer live version are reported', function () {
    $this->remote = ['2026-12-18-02-00-00.zip' => []];
    $this->artisan('cms:standby-sync')->assertFailed();
    expect(app(StandbyStatus::class)->get())->toMatchArray(['state' => 'warning', 'backup' => '2026-12-18-02-00-00.zip']);

    $this->remote = ['2026-12-22-02-00-00.zip' => []];
    DB::table('migrations')->insert(['migration' => '2027_01_01_000000_future', 'batch' => 99]);
    $this->artisan('cms:standby-sync')->assertFailed();
    expect(app(StandbyStatus::class)->get()['message'])->toContain('newer version');

    $this->remote = [];
    $this->artisan('cms:standby-sync')->assertFailed();
    expect(app(StandbyStatus::class)->get()['state'])->toBe('failed');
});

test('the sync refuses to run on the live server', function () {
    config(['cms.standby.enabled' => false]);

    $this->artisan('cms:standby-sync', ['--force' => true])->assertFailed();

    Process::assertNothingRan();
    expect($this->loader->loads)->toBe(0);
});

test('nothing is sent from a standby copy', function () {
    Standby::apply();

    expect(fn () => Http::timeout(2)->post('http://127.0.0.1:9/send'))->toThrow(ConnectionException::class, 'standby copy')
        ->and(config('mail.default'))->toBe('array');
});

test('a standby copy only schedules the sync', function () {
    $commands = function (bool $standby): string {
        config(['cms.standby.enabled' => $standby]);
        $this->app->forgetInstance(Schedule::class);
        Illuminate\Support\Facades\Schedule::clearResolvedInstances();
        require base_path('routes/console.php');

        return collect(app(Schedule::class)->events())->map(fn (Event $event) => (string) $event->command)->implode("\n");
    };

    expect($commands(true))->toContain('cms:standby-sync')->not->toContain('social:')->not->toContain('backup:')->not->toContain('publish-scheduled')
        ->and($commands(false))->toContain('social:refresh-tokens')->toContain('backup:run')->not->toContain('standby');
});

test('the copy opens under its own addresses, takes no forms, and says what it is', function () {
    $this->withoutVite();
    Site::findByKey(SiteKey::Pondok)->forceFill(['domain' => 'pondok-asli.id'])->save();
    config(['cms.sites.pondok.domain' => 'pondok.pi.test']);

    $this->get('http://pondok.pi.test/')->assertOk();
    $this->post('http://pondok.pi.test/penerimaan/daftar')->assertStatus(503);

    $this->actingAs(cmsUser(Role::Superadmin));
    $this->get(route('admin.data'))->assertOk()->assertSee(['This is the standby copy', 'Sync with the live server', 'Not synced yet.']);

    config(['cms.standby.enabled' => false]);
    $this->get('http://pondok.pi.test/')->assertNotFound();
    $this->get('http://pondok-asli.id/')->assertOk();
    $this->get(route('admin.data'))->assertDontSee('standby copy');
});
