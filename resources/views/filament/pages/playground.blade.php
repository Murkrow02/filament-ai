<x-filament-panels::page>
    @include('filament-ai::partials.styles')

    <form wire:submit="run">
        {{ $this->form }}

        <div style="display:flex;align-items:center;gap:.75rem;margin-top:1rem;">
            <x-filament::button type="submit" icon="heroicon-o-play" wire:loading.attr="disabled">
                Run
            </x-filament::button>

            <span wire:loading wire:target="run" style="font-size:.875rem;color:var(--fai-muted);">
                Retrieving...
            </span>
        </div>
    </form>

    @if ($error)
        <x-filament::section>
            <x-slot name="heading">Error</x-slot>
            <p style="font-size:.875rem;color:var(--danger-600);">{{ $error }}</p>
        </x-filament::section>
    @endif

    @if ($passages !== [])
        <x-filament::section>
            <x-slot name="heading">Retrieved passages ({{ count($passages) }})</x-slot>
            <x-slot name="description">
                In the order the retriever ranked them.
            </x-slot>

            <div style="display:flex;flex-direction:column;gap:1rem;">
                @foreach ($passages as $passage)
                    <x-filament-ai::chunk-card :passage="$passage" />
                @endforeach
            </div>
        </x-filament::section>
    @endif

    @if ($diagnostics !== [])
        <x-filament::section collapsible collapsed>
            <x-slot name="heading">Diagnostics</x-slot>

            <pre style="overflow-x:auto;font-size:.75rem;">{{ json_encode($diagnostics, JSON_PRETTY_PRINT) }}</pre>
        </x-filament::section>
    @endif


</x-filament-panels::page>
