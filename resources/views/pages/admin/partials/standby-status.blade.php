{{-- Result of the last sync, on the Data page of a standby copy. --}}
@php
    $standbyStatus = app(App\Services\Standby\StandbyStatus::class);
    $sync = $standbyStatus->get();
    $dataFrom = $standbyStatus->dataFrom();
    $time = fn (string $key) => isset($sync[$key]) ? \Illuminate\Support\Carbon::parse($sync[$key])->translatedFormat('d M Y H:i') : '–';
    [$color, $label] = match ($sync['state'] ?? null) {
        'ok' => ['emerald', __('Up to date')],
        'running' => ['sky', __('Sync running…')],
        'warning' => ['amber', __('Needs attention')],
        'failed' => ['red', __('Last sync failed')],
        default => ['zinc', __('Not synced yet.')],
    };
@endphp

<flux:card class="space-y-3">
    <div class="flex flex-wrap items-center justify-between gap-2">
        <flux:heading>{{ __('Sync with the live server') }}</flux:heading>
        <flux:badge size="sm" :color="$color">{{ $label }}</flux:badge>
    </div>
    <flux:text size="sm">
        {{ __('Data in this copy: :date', ['date' => $dataFrom?->translatedFormat('d M Y H:i') ?? '–']) }} ·
        {{ __('Restored: :date', ['date' => $time('synced_at')]) }} ·
        {{ __('Last checked: :date', ['date' => $time('checked_at')]) }}
    </flux:text>
    @if (! empty($sync['message']))
        <flux:callout icon="exclamation-triangle" :color="$color" :text="$sync['message']" />
    @endif
</flux:card>
