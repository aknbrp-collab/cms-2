<?php

use App\Enums\ContentStatus;
use App\Enums\Role;
use App\Enums\SiteKey;
use App\Jobs\WipeData;
use App\Models\Alumnus;
use App\Models\AuditLog;
use App\Models\Gallery;
use App\Models\MediaAsset;
use App\Models\Post;
use App\Models\Site;
use App\Models\User;
use App\Services\DataWipe;
use App\Support\DataGroups;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function () {
    seedCms();
    Storage::fake('public');
    $this->pondok = Site::findByKey(SiteKey::Pondok);
});

function wipeAsset(Site $site, string $name = 'foto.jpg'): MediaAsset
{
    $asset = MediaAsset::query()->create(['site_id' => $site->id, 'title' => $name]);
    $asset->addMedia(UploadedFile::fake()->image($name))->toMediaCollection('file');

    return $asset;
}

test('every table is in a group or kept', function () {
    $tables = collect(Schema::getTableListing(schemaQualified: false))->reject(fn (string $table) => str_starts_with($table, 'sqlite_'));
    $covered = [...array_merge(...array_values(DataGroups::TABLES)), ...DataGroups::KEPT];

    expect($tables->diff($covered)->values()->all())->toBe([])
        ->and(array_intersect(array_merge(...array_values(DataGroups::TABLES)), DataGroups::KEPT))->toBe([]);
});

test('tables are deleted before the tables they point at', function () {
    $order = app(DataWipe::class)->deletionOrder(DataGroups::tables(array_keys(DataGroups::TABLES)));
    $position = array_flip($order);

    expect($position['gallery_items'])->toBeLessThan($position['galleries'])
        ->and($position['admission_documents'])->toBeLessThan($position['admission_registrations'])
        ->and($position['admission_registrations'])->toBeLessThan($position['admission_periods'])
        ->and($position['menu_items'])->toBeLessThan($position['menus'])
        ->and($position['courses'])->toBeLessThan($position['programs']);
});

test('content and the media library go with their files and SEO data; other groups stay', function () {
    $asset = wipeAsset($this->pondok);
    $file = $asset->getFirstMedia('file')->getPathRelativeToRoot();
    $post = Post::factory()->for($this->pondok)->status(ContentStatus::Published)->create(['featured_image_id' => $asset->id]);
    $post->seo()->create(['meta_title' => 'SEO berita']);
    $gallery = Gallery::factory()->for($this->pondok)->create();
    $gallery->items()->create(['media_asset_id' => $asset->id]);
    Alumnus::query()->create(['site_id' => $this->pondok->id, 'name' => 'Tetap Ada', 'graduation_year' => 2020]);
    $this->pondok->addMedia(UploadedFile::fake()->image('logo.png'))->toMediaCollection('logo');
    Storage::disk('public')->assertExists($file);

    $counts = app(DataWipe::class)->handle(['konten', 'media'], 'Tester');

    expect($counts['media'])->toBe(1)
        ->and(Post::withoutGlobalScopes()->count())->toBe(0)
        ->and(Gallery::withoutGlobalScopes()->count())->toBe(0)
        ->and(MediaAsset::withoutGlobalScopes()->count())->toBe(0)
        ->and(DB::table('seo_meta')->count())->toBe(0)
        ->and(DB::table('media')->where('model_type', 'media_asset')->count())->toBe(0)
        ->and(Alumnus::withoutGlobalScopes()->count())->toBe(1)
        ->and($this->pondok->fresh()->brandingUrl('logo'))->not->toBe('')
        ->and(AuditLog::query()->where('event', 'data.wiped')->sole()->meta)->toMatchArray(['groups' => ['konten', 'media'], 'by' => 'Tester']);
    Storage::disk('public')->assertMissing($file);
});

test('staff accounts go, superadmins stay, and what staff wrote keeps without an author', function () {
    $superadmin = cmsUser(Role::Superadmin);
    $staff = cmsUser(Role::PondokAdmin);
    $post = Post::factory()->for($this->pondok)->create(['author_id' => $staff->id]);
    DB::table('sessions')->insert(['id' => 'sesi-staf', 'user_id' => $staff->id, 'payload' => '', 'last_activity' => time()]);

    app(DataWipe::class)->handle([DataGroups::STAFF]);

    expect(User::query()->pluck('id')->all())->toBe([$superadmin->id])
        ->and($post->fresh()->author_id)->toBeNull()
        ->and(DB::table('sessions')->where('id', 'sesi-staf')->exists())->toBeFalse()
        ->and(DB::table('model_has_roles')->where('model_id', $staff->id)->exists())->toBeFalse();
});

test('the log group empties the audit log, which then records the wipe', function () {
    AuditLog::query()->create(['event' => 'lama', 'created_at' => now()->subYear()]);

    app(DataWipe::class)->handle([DataGroups::LOG]);

    expect(AuditLog::query()->pluck('event')->all())->toBe(['data.wiped']);
});

test('the job backs up first, and deletes nothing when the backup fails', function () {
    Alumnus::query()->create(['site_id' => $this->pondok->id, 'name' => 'Alumni', 'graduation_year' => 2020]);
    Artisan::shouldReceive('call')->once()->andReturn(1);
    Artisan::shouldReceive('output')->andReturn('pg_dump: not found');

    (new WipeData(['alumni']))->handle(app(DataWipe::class));

    expect(WipeData::status())->toMatchArray(['state' => 'failed'])
        ->and(WipeData::status()['message'])->toContain('nothing was deleted')
        ->and(Alumnus::withoutGlobalScopes()->count())->toBe(1);
});

test('superadmins tick groups, re-enter the password and type DELETE', function () {
    Queue::fake();
    Alumnus::query()->create(['site_id' => $this->pondok->id, 'name' => 'Alumni', 'graduation_year' => 2020]);
    $this->actingAs(cmsUser(Role::Superadmin, ['password' => 'rahasia-admin']));

    Livewire::test('pages::admin.data')
        ->assertSee(['Delete data', 'News &amp; content', 'Alumni', '1 record', 'Superadmin accounts, both sites'], false)
        ->call('startWipe')
        ->assertHasErrors('wipeGroups')
        ->set('wipeGroups', ['alumni', 'konten'])
        ->set('wipePassword', 'salah')
        ->set('wipeConfirmation', 'DELETE')
        ->call('startWipe')
        ->assertHasErrors('wipePassword')
        ->set('wipePassword', 'rahasia-admin')
        ->call('startWipe')
        ->assertHasNoErrors()
        ->assertSee('Backing up first');

    Queue::assertPushed(WipeData::class, fn (WipeData $job) => $job->groups === ['konten', 'alumni']);
    expect(Alumnus::withoutGlobalScopes()->count())->toBe(1);
});

test('the command lists and deletes groups', function () {
    Alumnus::query()->create(['site_id' => $this->pondok->id, 'name' => 'Alumni', 'graduation_year' => 2020]);

    $this->artisan('cms:wipe', ['--list' => true])->expectsOutputToContain('alumni (Alumni)')->assertSuccessful();
    $this->artisan('cms:wipe', ['groups' => ['bukan-grup'], '--force' => true])->assertFailed();
    $this->artisan('cms:wipe', ['groups' => ['alumni'], '--force' => true, '--no-backup' => true])
        ->expectsOutputToContain('alumni: 1 records deleted')
        ->assertSuccessful();

    expect(Alumnus::withoutGlobalScopes()->count())->toBe(0);
});
