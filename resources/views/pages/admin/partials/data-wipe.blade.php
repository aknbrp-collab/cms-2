{{-- Delete whole groups of data (needs data.purge), after the SIAKAD design. --}}
@php
    use App\Support\DataGroups;

    $wipe = $this->wipeStatus;
    $labels = DataGroups::labels();
@endphp

<flux:card class="space-y-4 border-red-200! dark:border-red-900!">
    <div>
        <flux:heading class="flex items-center gap-2"><flux:icon.exclamation-triangle class="size-5 text-red-600" /> {{ __('Delete data') }}</flux:heading>
        <flux:text size="sm" class="mt-1">{{ __('Tick what to delete. Superadmin accounts, both sites with their identity, appearance and settings, roles, and the backups always stay. A backup of the current state is taken first.') }}</flux:text>
    </div>

    @if ($wipe)
        @if ($this->wiping)
            <flux:callout icon="arrow-path" color="sky" :heading="__('Deleting…')" :text="($wipe['state'] ?? '') === 'deleting' ? __('Deleting the data…') : __('Backing up first…')" />
        @elseif (($wipe['state'] ?? '') === 'failed')
            <flux:callout icon="exclamation-triangle" color="red" :heading="__('Deleting failed')" :text="$wipe['message'] ?? ''" />
        @elseif (($wipe['state'] ?? '') === 'done')
            <flux:callout icon="check-circle" color="emerald" :heading="__('Data deleted')">
                <flux:callout.text>
                    @foreach ($wipe['counts'] ?? [] as $group => $count)
                        {{ $labels[$group] ?? $group }}: {{ trans_choice(':count record|:count records', $count) }}@if (! $loop->last) · @endif
                    @endforeach
                </flux:callout.text>
            </flux:callout>
        @endif
    @endif

    <form wire:submit="startWipe" class="space-y-4">
        <div class="divide-y divide-zinc-200 rounded-lg border border-zinc-200 dark:divide-zinc-700 dark:border-zinc-700">
            @foreach (DataGroups::labels() as $group => $label)
                <label wire:key="wipe-{{ $group }}" class="flex cursor-pointer items-start gap-3 p-3 hover:bg-zinc-50 dark:hover:bg-zinc-800/50">
                    <input type="checkbox" wire:model.live="wipeGroups" value="{{ $group }}" class="mt-1 size-4 rounded border-zinc-300 text-red-600 focus:ring-red-500" @disabled($this->wiping)>
                    <span class="min-w-0">
                        <span class="font-medium">{{ $label }}</span>
                        <span class="text-sm text-zinc-500">{{ trans_choice(':count record|:count records', $this->wipeCounts[$group] ?? 0) }}</span>
                        <span class="block text-sm text-zinc-500">{{ DataGroups::descriptions()[$group] }}</span>
                    </span>
                </label>
            @endforeach
        </div>
        <flux:error name="wipeGroups" />

        @if ($wipeGroups !== [])
            <div class="grid gap-3 sm:grid-cols-[1fr_1fr_auto] sm:items-end">
                <flux:input type="password" wire:model="wipePassword" :label="__('Your password')" autocomplete="current-password" />
                <flux:input wire:model="wipeConfirmation" :label="__('Type DELETE to confirm')" autocomplete="off" class="font-mono" />
                <flux:button type="submit" variant="danger" icon="trash" :disabled="$this->wiping">{{ __('Delete the ticked data') }}</flux:button>
            </div>
            <flux:error name="wipePassword" />
            <flux:error name="wipeConfirmation" />
        @endif
    </form>
</flux:card>
