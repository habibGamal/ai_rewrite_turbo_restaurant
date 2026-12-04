<x-filament-panels::page>
    <div class="space-y-6">
        <form wire:submit.prevent class="space-y-6">
            {{ $this->form }}

            <div class="flex flex-wrap gap-3">
                {{ $this->dryRunAction }}
                {{ $this->importAction }}
            </div>
        </form>

        {{ $this->table }}
    </div>

    <x-filament-actions::modals />
</x-filament-panels::page>
