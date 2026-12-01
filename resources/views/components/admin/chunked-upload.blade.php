@props([
    // Where the pieces are posted (App\Support\ChunkedUpload).
    'url',
    // Livewire method called with the final JSON answer, e.g. "backupUploaded".
    'done',
    // Key of the answer passed to that method, e.g. "path" or "import".
    'result',
    'maxBytes',
])

{{-- A file input that sends a .zip in 8 MB pieces, with a progress bar. --}}
<div
    {{ $attributes->class('space-y-2') }}
    x-data="{
        file: null,
        progress: 0,
        busy: false,
        error: '',
        chunkSize: {{ App\Support\ChunkedUpload::CHUNK_SIZE }},
        maxBytes: {{ (int) $maxBytes }},
        async upload() {
            this.error = '';
            if (! this.file) { return; }
            if (! this.file.name.toLowerCase().endsWith('.zip')) { this.error = @js(__('Choose a .zip file.')); return; }
            if (this.file.size > this.maxBytes) { this.error = @js(__('The file is larger than the upload limit.')); return; }
            this.busy = true;
            this.progress = 0;
            // randomUUID needs HTTPS; plain http (local) gets the same format another way.
            const id = window.crypto?.randomUUID ? crypto.randomUUID()
                : '10000000-1000-4000-8000-100000000000'.replace(/[018]/g, c => (c ^ crypto.getRandomValues(new Uint8Array(1))[0] & 15 >> c / 4).toString(16));
            const chunks = Math.max(1, Math.ceil(this.file.size / this.chunkSize));
            try {
                for (let index = 0; index < chunks; index++) {
                    const form = new FormData();
                    form.append('upload_id', id);
                    form.append('index', index);
                    form.append('chunks', chunks);
                    form.append('size', this.file.size);
                    form.append('name', this.file.name);
                    form.append('chunk', this.file.slice(index * this.chunkSize, (index + 1) * this.chunkSize), 'chunk');
                    const response = await fetch(@js($url), {
                        method: 'POST',
                        headers: { 'X-CSRF-TOKEN': @js(csrf_token()), 'Accept': 'application/json' },
                        body: form,
                    });
                    const answer = await response.json().catch(() => ({}));
                    if (! response.ok) { throw new Error(answer.message || @js(__('The upload failed (HTTP :status).', ['status' => '_'])).replace('_', response.status)); }
                    this.progress = Math.round(((index + 1) / chunks) * 100);
                    if (answer.done) {
                        this.file = null;
                        this.$refs.input.value = '';
                        await $wire.{{ $done }}(answer[@js($result)]);
                    }
                }
            } catch (error) {
                this.error = error.message;
            } finally {
                this.busy = false;
            }
        },
    }"
>
    <div class="flex flex-wrap items-center gap-3">
        <input type="file" accept=".zip" x-ref="input" x-on:change="file = $event.target.files[0] ?? null" x-bind:disabled="busy"
            class="block text-sm text-zinc-700 file:me-3 file:rounded-md file:border-0 file:bg-zinc-100 file:px-3 file:py-2 file:text-sm file:font-medium hover:file:bg-zinc-200 dark:text-zinc-300 dark:file:bg-zinc-700 dark:hover:file:bg-zinc-600">
        <flux:button icon="arrow-up-tray" x-on:click="upload()" x-bind:disabled="! file || busy">{{ __('Upload') }}</flux:button>
    </div>

    <div x-show="busy" x-cloak class="space-y-1">
        <div class="h-2 overflow-hidden rounded-full bg-zinc-200 dark:bg-zinc-700">
            <div class="h-full bg-emerald-600 transition-all" x-bind:style="`width: ${progress}%`"></div>
        </div>
        <flux:text size="sm"><span x-text="progress"></span>% · {{ __('Keep this page open until the upload finishes.') }}</flux:text>
    </div>

    <flux:callout x-show="error" x-cloak icon="exclamation-triangle" color="red"><flux:callout.text x-text="error" /></flux:callout>
</div>
