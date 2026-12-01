{{-- Upload a backup .zip (needs data.restore). On success the restore dialog opens for it. --}}
@php
    $folder = Storage::disk('local')->path(app(App\Services\Backups::class)->name());
@endphp

<flux:card class="space-y-3">
    <div>
        <flux:heading class="flex items-center gap-2"><flux:icon.arrow-up-tray class="size-5 text-zinc-500" /> {{ __('Restore from a file') }}</flux:heading>
        <flux:text size="sm" class="mt-1">{{ __('Upload a backup .zip of this CMS (e.g. downloaded earlier or from another server), up to :size GB. It is added to the backups on this server, and you can restore it right away.', ['size' => round(config('cms.backup_upload_max_mb') / 1024, 1)]) }}</flux:text>
    </div>

    <x-admin.chunked-upload :url="route('admin.data.upload')" done="backupUploaded" result="path" :max-bytes="(int) config('cms.backup_upload_max_mb') * 1024 * 1024" />

    <flux:text size="sm">{{ __('Very large backups can also be copied on the server into :folder; they then appear in the list above.', ['folder' => $folder]) }}</flux:text>
</flux:card>
