<?php

use App\Enums\SiteKey;
use App\Models\AppSetting;
use App\Models\IntegrationLog;
use App\Siakad\SiakadSettings;
use App\Support\Audit;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('SIAKAD integration')] class extends Component {
    public bool $enabled = false;

    public string $baseUrl = '';

    public string $site = 'mahad';

    public string $mediaHosts = '';

    /** New values only; empty keeps the saved ones (which are never sent to the browser). */
    public string $apiKey = '';

    public string $webhookSecret = '';

    public ?bool $testOk = null;

    public string $testResult = '';

    public function mount(): void
    {
        $this->authorize('siakad_integration.view');
        $this->fill([
            'enabled' => SiakadSettings::enabled(),
            'baseUrl' => (string) config('siakad.base_url'),
            'site' => (string) config('siakad.site'),
            'mediaHosts' => implode(', ', (array) config('siakad.media_hosts')),
        ]);
    }

    /**
     * @return list<array{label: string, ok: bool, detail: string}>
     */
    #[Computed]
    public function checks(): array
    {
        return SiakadSettings::checks();
    }

    /**
     * @return Collection<int, IntegrationLog>
     */
    #[Computed]
    public function recent(): Collection
    {
        return IntegrationLog::query()->where('system', 'siakad')->latest()->limit(10)->get();
    }

    #[Computed]
    public function hasApiKey(): bool
    {
        return filled(config('siakad.api_key'));
    }

    #[Computed]
    public function hasSecret(): bool
    {
        return filled(config('siakad.webhook_secret'));
    }

    public function generate(string $field): void
    {
        $this->authorize('siakad_integration.update');
        abort_unless(in_array($field, ['apiKey', 'webhookSecret'], true), 404);

        $this->{$field} = bin2hex(random_bytes(32));
    }

    public function save(): void
    {
        $this->authorize('siakad_integration.update');

        $this->validate([
            'enabled' => ['boolean'],
            'baseUrl' => ['nullable', 'url:https,http', 'max:500', 'required_if:enabled,true'],
            'site' => ['required', 'in:'.implode(',', array_column(SiteKey::cases(), 'value'))],
            'mediaHosts' => ['nullable', 'string', 'max:1000'],
            'apiKey' => ['nullable', 'string', 'min:16', 'max:500'],
            'webhookSecret' => ['nullable', 'string', 'min:'.SiakadSettings::MIN_SECRET_LENGTH, 'max:500'],
        ], [], [
            'baseUrl' => __('SIAKAD address'),
            'apiKey' => __('API key'),
            'webhookSecret' => __('shared secret'),
        ]);

        if ($this->enabled && blank($this->apiKey) && ! $this->hasApiKey) {
            $this->addError('apiKey', __('Enter the API key to switch the connection on.'));

            return;
        }

        if ($this->enabled && blank($this->webhookSecret) && ! $this->hasSecret) {
            $this->addError('webhookSecret', __('Enter the shared secret to switch the connection on.'));

            return;
        }

        AppSetting::write('siakad.enabled', $this->enabled ? '1' : '0');
        AppSetting::write('siakad.base_url', rtrim(trim($this->baseUrl), '/'));
        AppSetting::write('siakad.site', $this->site);
        AppSetting::write('siakad.media_hosts', trim($this->mediaHosts));

        if (filled($this->apiKey)) {
            AppSetting::writeSecret('siakad.api_key', trim($this->apiKey));
        }

        if (filled($this->webhookSecret)) {
            AppSetting::writeSecret('siakad.webhook_secret', trim($this->webhookSecret));
        }

        SiakadSettings::apply();
        Audit::record('siakad.settings_updated', meta: [
            'enabled' => $this->enabled,
            'base_url' => $this->baseUrl,
            'site' => $this->site,
            'api_key_changed' => filled($this->apiKey),
            'secret_changed' => filled($this->webhookSecret),
        ]);

        $this->reset('apiKey', 'webhookSecret');
        unset($this->checks, $this->hasApiKey, $this->hasSecret);
        Flux::toast(variant: 'success', text: __('SIAKAD settings saved.'));
    }

    public function test(): void
    {
        $this->authorize('siakad_integration.update');

        ['ok' => $this->testOk, 'message' => $this->testResult] = SiakadSettings::testConnection();

        unset($this->recent, $this->checks);
        Flux::toast(variant: $this->testOk ? 'success' : 'danger', text: $this->testResult);
    }
}; ?>

<div class="flex w-full max-w-4xl flex-1 flex-col gap-6">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <flux:heading size="xl">{{ __('SIAKAD integration') }}</flux:heading>
            <flux:text class="mt-1">{{ __('The link with SIAKAD: articles and Tanya Hukum answers arrive from SIAKAD, questions are sent to it. Set the same values here and in SIAKAD.') }}</flux:text>
        </div>
        @can('siakad_integration.update')
            <flux:button icon="signal" wire:click="test">{{ __('Test connection') }}</flux:button>
        @endcan
    </div>

    @if ($testResult !== '')
        <flux:callout :color="$testOk ? 'emerald' : 'red'" :icon="$testOk ? 'check-circle' : 'exclamation-triangle'" :text="$testResult" />
    @endif

    <flux:card class="divide-y divide-zinc-200 p-0! dark:divide-zinc-700">
        @foreach ($this->checks as $check)
            <div class="flex items-start gap-3 px-4 py-3">
                @if ($check['ok'])
                    <flux:icon.check-circle class="mt-0.5 size-5 shrink-0 text-emerald-600" />
                @else
                    <flux:icon.exclamation-circle class="mt-0.5 size-5 shrink-0 text-amber-500" />
                @endif
                <div class="min-w-0">
                    <div class="font-medium">{{ $check['label'] }}</div>
                    <div class="text-sm break-words text-zinc-500">{{ $check['detail'] }}</div>
                </div>
            </div>
        @endforeach
    </flux:card>

    @can('siakad_integration.update')
        <form wire:submit="save">
            <flux:card class="space-y-5">
                <flux:heading>{{ __('Connection') }}</flux:heading>
                <flux:switch wire:model="enabled" :label="__('Connect to SIAKAD')" :description="__('Off: Tanya Hukum questions are not sent (simulation). Incoming articles and answers only need the shared secret.')" />
                <flux:input wire:model="baseUrl" :label="__('SIAKAD address')" placeholder="https://siamad.madutragung.my.id/api/cms" :description="__('SIAKAD\'s web address followed by /api/cms.')" />

                <flux:field>
                    <flux:label>{{ __('API key') }}</flux:label>
                    <flux:input.group>
                        <flux:input wire:model="apiKey" autocomplete="off" class="font-mono" :placeholder="$this->hasApiKey ? __('Saved. Type or generate a new one to replace it.') : __('The value of SIAKAD_API_KEY in SIAKAD\'s .env')" />
                        <flux:button wire:click="generate('apiKey')" icon="sparkles">{{ __('Generate') }}</flux:button>
                    </flux:input.group>
                    <flux:description>{{ __('The CMS sends it to SIAKAD with every question. Same value as SIAKAD_API_KEY in SIAKAD.') }}</flux:description>
                    <flux:error name="apiKey" />
                </flux:field>

                <flux:field>
                    <flux:label>{{ __('Shared secret') }}</flux:label>
                    <flux:input.group>
                        <flux:input wire:model="webhookSecret" autocomplete="off" class="font-mono" :placeholder="$this->hasSecret ? __('Saved. Type or generate a new one to replace it.') : __('The value of CMS_WEBHOOK_SECRET in SIAKAD\'s .env')" />
                        <flux:button wire:click="generate('webhookSecret')" icon="sparkles">{{ __('Generate') }}</flux:button>
                    </flux:input.group>
                    <flux:description>{{ __('Signs the calls both ways (at least :count characters). Same value as CMS_WEBHOOK_SECRET in SIAKAD.', ['count' => SiakadSettings::MIN_SECRET_LENGTH]) }}</flux:description>
                    <flux:error name="webhookSecret" />
                </flux:field>

                @if ($apiKey !== '' || $webhookSecret !== '')
                    <flux:callout icon="clipboard-document" color="amber" :text="__('Copy the new values into SIAKAD\'s .env before saving: once saved they are no longer shown.')" />
                @endif

                <div class="grid gap-4 sm:grid-cols-2">
                    <flux:select wire:model="site" :label="__('Site that receives SIAKAD articles')">
                        @foreach (SiteKey::cases() as $siteKey)
                            <option value="{{ $siteKey->value }}">{{ config("cms.sites.{$siteKey->value}.name") }}</option>
                        @endforeach
                    </flux:select>
                    <flux:input wire:model="mediaHosts" :label="__('Picture hosts (optional)')" :description="__('Where article pictures may be downloaded from, comma separated. Empty: the SIAKAD address\'s host.')" />
                </div>

                <div class="flex justify-end">
                    <flux:button type="submit" variant="primary">{{ __('Save') }}</flux:button>
                </div>
            </flux:card>
        </form>
    @endcan

    <flux:card class="space-y-3">
        <flux:heading>{{ __('In SIAKAD') }}</flux:heading>
        <flux:text size="sm">{{ __('Put these lines in SIAKAD\'s .env (on its server), then run php artisan config:cache there.') }}</flux:text>
        <pre class="overflow-x-auto rounded-lg bg-zinc-100 p-3 font-mono text-xs dark:bg-zinc-800">CMS_WEBHOOK_URL={{ SiakadSettings::webhookUrl() }}
CMS_WEBHOOK_SECRET={{ __('(the shared secret above)') }}
SIAKAD_API_KEY={{ __('(the API key above)') }}</pre>
        <flux:text size="sm">{{ __('Then use "Test connection" here and in SIAKAD (Integrasi CMS).') }}</flux:text>
    </flux:card>

    <flux:card class="space-y-3">
        <div class="flex items-center justify-between gap-2">
            <flux:heading>{{ __('Recent calls') }}</flux:heading>
            @can('integration_logs.view')
                <flux:link :href="route('admin.integration-logs')" wire:navigate class="text-sm">{{ __('Integration log') }} →</flux:link>
            @endcan
        </div>
        @forelse ($this->recent as $log)
            <div wire:key="log-{{ $log->id }}" class="flex flex-wrap items-center justify-between gap-2 text-sm">
                <span class="flex items-center gap-2">
                    <flux:badge size="sm" :color="$log->status === IntegrationLog::SUCCESS ? 'emerald' : 'red'">{{ $log->http_status ?? $log->status }}</flux:badge>
                    <span>{{ $log->direction === IntegrationLog::INBOUND ? '←' : '→' }} {{ Str::headline($log->action) }}</span>
                    @if ($log->error)
                        <span class="text-xs text-red-600 dark:text-red-400">{{ Str::limit($log->error, 100) }}</span>
                    @endif
                </span>
                <span class="text-xs text-zinc-500">{{ $log->created_at?->diffForHumans() }}</span>
            </div>
        @empty
            <flux:text size="sm">{{ __('No calls yet.') }}</flux:text>
        @endforelse
    </flux:card>
</div>
