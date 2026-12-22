@if (App\Support\Standby::enabled())
    @php($dataFrom = app(App\Services\Standby\StandbyStatus::class)->dataFrom())
    <flux:callout icon="exclamation-triangle" color="amber" class="mb-6" :heading="__('This is the standby copy, not the live CMS')">
        <flux:callout.text>
            {{ __('Changes made here are lost at the next sync, and nothing is sent from here.') }}
            {{ $dataFrom ? __('Data of :date.', ['date' => $dataFrom->translatedFormat('d M Y H:i')]) : __('Not synced yet.') }}
        </flux:callout.text>
    </flux:callout>
@endif
