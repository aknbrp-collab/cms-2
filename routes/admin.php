<?php

use App\Cms\Resources;
use App\Http\Controllers\Admin\AdmissionDocumentFileController;
use App\Http\Controllers\Admin\AlumniTemplateController;
use App\Http\Controllers\Admin\DownloadBackupController;
use App\Http\Controllers\Admin\ExportRegistrationsController;
use App\Http\Controllers\Admin\InstagramUploadController;
use App\Http\Controllers\Admin\SocialConnectController;
use App\Http\Controllers\Admin\SwitchSiteController;
use App\Http\Controllers\Admin\UploadBackupChunkController;
use App\Http\Middleware\EnsureAdminAccess;
use App\Http\Middleware\SetAdminSite;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'verified', EnsureAdminAccess::class, SetAdminSite::class])->group(function () {
    Route::livewire('dashboard', 'pages::admin.dashboard')->name('dashboard');

    Route::post('switch-site', SwitchSiteController::class)->name('admin.switch-site');

    // Content
    Route::livewire('posts', 'pages::admin.posts.index')->name('admin.posts.index');
    Route::livewire('posts/create', 'pages::admin.posts.edit')->name('admin.posts.create');
    Route::livewire('posts/{post}/edit', 'pages::admin.posts.edit')->name('admin.posts.edit');

    Route::livewire('pages', 'pages::admin.pages.index')->name('admin.pages.index');
    Route::livewire('pages/create', 'pages::admin.pages.edit')->name('admin.pages.create');
    Route::livewire('pages/{page}/edit', 'pages::admin.pages.edit')->name('admin.pages.edit');

    Route::livewire('events', 'pages::admin.events.index')->name('admin.events.index');
    Route::livewire('events/create', 'pages::admin.events.edit')->name('admin.events.create');
    Route::livewire('events/{event}/edit', 'pages::admin.events.edit')->name('admin.events.edit');

    Route::livewire('galleries', 'pages::admin.galleries.index')->name('admin.galleries.index');
    Route::livewire('galleries/create', 'pages::admin.galleries.edit')->name('admin.galleries.create');
    Route::livewire('galleries/{gallery}/edit', 'pages::admin.galleries.edit')->name('admin.galleries.edit');

    Route::livewire('faqs', 'pages::admin.faqs')->name('admin.faqs');
    Route::livewire('leaders', 'pages::admin.leaders')->name('admin.leaders');
    Route::livewire('hero-slides', 'pages::admin.hero-slides')->name('admin.hero-slides');

    Route::livewire('admissions', 'pages::admin.admissions.index')->name('admin.admissions.index');
    Route::livewire('admissions/create', 'pages::admin.admissions.edit')->name('admin.admissions.create');
    Route::livewire('admissions/{period}/edit', 'pages::admin.admissions.edit')->name('admin.admissions.edit');
    Route::livewire('admissions/registrations', 'pages::admin.admissions.registrations')->name('admin.admissions.registrations');
    Route::get('admissions/registrations/export', ExportRegistrationsController::class)
        ->middleware('can:admissions.view')
        ->name('admin.admissions.export');
    Route::get('admissions/documents/{document}', AdmissionDocumentFileController::class)
        ->middleware('can:admissions.view')
        ->name('admin.admissions.document');

    Route::livewire('resources/{resource}', 'pages::admin.resource')
        ->whereIn('resource', array_keys(Resources::all()))
        ->name('admin.resources');
    Route::livewire('programs/{program}/curriculum', 'pages::admin.programs.curriculum')->name('admin.programs.curriculum');
    Route::livewire('education-units/{unit}/curriculum', 'pages::admin.education-units.curriculum')->name('admin.education-units.curriculum');
    Route::livewire('alumni/import', 'pages::admin.alumni.import')->name('admin.alumni.import');
    Route::get('alumni/template.csv', AlumniTemplateController::class)
        ->middleware('can:alumni.create')
        ->name('admin.alumni.template');

    Route::livewire('publications', 'pages::admin.publications.index')->name('admin.publications.index');
    Route::livewire('publications/create', 'pages::admin.publications.edit')->name('admin.publications.create');
    Route::livewire('publications/{publication}/edit', 'pages::admin.publications.edit')->name('admin.publications.edit');

    // Social media
    Route::livewire('social/accounts', 'pages::admin.social.accounts')
        ->middleware('can:social_accounts.view')
        ->name('admin.social.accounts');
    Route::get('social/connect/{provider}', [SocialConnectController::class, 'redirect'])->name('social.connect');
    Route::get('social/callback/{app}', [SocialConnectController::class, 'callback'])->name('social.callback');
    Route::livewire('social/posts', 'pages::admin.social.posts')
        ->middleware('can:social_posts.view')
        ->name('admin.social.posts');
    Route::livewire('social/posts/create', 'pages::admin.social.compose')
        ->middleware('can:social_posts.create')
        ->name('admin.social.create');
    Route::livewire('social/posts/{post}/edit', 'pages::admin.social.compose')
        ->middleware('can:social_posts.view')
        ->name('admin.social.edit');
    Route::livewire('social/calendar', 'pages::admin.social.calendar')
        ->middleware('can:social_posts.view')
        ->name('admin.social.calendar');

    // SIAKAD integration
    Route::livewire('siakad/articles', 'pages::admin.siakad-articles.index')->name('admin.siakad-articles.index');
    Route::livewire('siakad/articles/{article}', 'pages::admin.siakad-articles.show')->name('admin.siakad-articles.show');
    Route::livewire('tanya-hukum', 'pages::admin.legal-questions.index')->name('admin.legal-questions.index');
    Route::livewire('tanya-hukum/{question}', 'pages::admin.legal-questions.show')->name('admin.legal-questions.show');
    Route::livewire('integrations/siakad', 'pages::admin.siakad-integration')
        ->middleware('can:siakad_integration.view')
        ->name('admin.siakad-integration');
    Route::livewire('integration-logs', 'pages::admin.integration-logs')
        ->middleware('can:integration_logs.view')
        ->name('admin.integration-logs');

    Route::livewire('categories', 'pages::admin.categories')
        ->middleware('can:categories.view')
        ->name('admin.categories');

    Route::livewire('review', 'pages::admin.review')
        ->middleware('can:review-content')
        ->name('admin.review');

    Route::livewire('media', 'pages::admin.media')
        ->middleware('can:media.view')
        ->name('admin.media');

    // Website
    Route::livewire('menus', 'pages::admin.menus')->name('admin.menus');

    Route::livewire('site-settings', 'pages::admin.site-settings')->name('admin.site-settings');

    // System
    Route::livewire('users', 'pages::admin.users.index')
        ->middleware('can:users.view')
        ->name('admin.users.index');

    Route::livewire('roles', 'pages::admin.roles')
        ->middleware('can:roles.view')
        ->name('admin.roles');

    Route::livewire('audit-logs', 'pages::admin.audit-logs')
        ->middleware('can:audit_logs.view')
        ->name('admin.audit-logs');

    Route::livewire('data', 'pages::admin.data')
        ->middleware('can:data.view')
        ->name('admin.data');
    Route::get('data/download', DownloadBackupController::class)
        ->middleware('can:data.backup')
        ->name('admin.data.download');
    Route::livewire('data/instagram', 'pages::admin.instagram-import')
        ->middleware('can:posts.publish')
        ->name('admin.instagram-import');
    Route::post('data/instagram/upload', [InstagramUploadController::class, 'upload'])
        ->middleware(['can:posts.publish', 'throttle:600,1'])
        ->name('admin.instagram-import.upload');
    Route::get('data/instagram/{import}/{key}/{number}', [InstagramUploadController::class, 'photo'])
        ->whereUuid('import')
        ->whereNumber('number')
        ->middleware('can:posts.publish')
        ->name('admin.instagram-import.photo');
    Route::post('data/upload', UploadBackupChunkController::class)
        ->middleware(['can:data.restore', 'throttle:600,1'])
        ->name('admin.data.upload');
});
