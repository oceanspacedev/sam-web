<div x-data="{ copied: false }" class="space-y-3">
    <textarea
        x-ref="code"
        readonly
        rows="4"
        aria-label="Kode koneksi"
        x-on:focus="$el.select()"
        class="w-full resize-none rounded-lg border border-gray-300 bg-gray-50 p-3 font-mono text-xs break-all text-gray-950 dark:border-white/10 dark:bg-white/5 dark:text-white"
    >{{ $code }}</textarea>
    <x-filament::button
        icon="heroicon-o-clipboard"
        x-on:click="navigator.clipboard.writeText($refs.code.value).then(() => copied = true)"
    >
        <span x-text="copied ? 'Tersalin' : 'Salin kode'">Salin kode</span>
    </x-filament::button>
</div>
