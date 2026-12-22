<x-layouts::app.sidebar :title="$title ?? null">
    <flux:main>
        <x-admin.standby-banner />
        {{ $slot }}
    </flux:main>
</x-layouts::app.sidebar>
