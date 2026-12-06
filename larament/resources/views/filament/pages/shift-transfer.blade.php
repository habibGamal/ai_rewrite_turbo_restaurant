<x-filament-panels::page>
    <div class="space-y-6">
        <x-filament::tabs>
            <x-filament::tabs.item
                :active="$activeTab === 'split'"
                wire:click="$set('activeTab', 'split')"
                icon="heroicon-o-scissors"
            >
                تقسيم وردية
            </x-filament::tabs.item>
            <x-filament::tabs.item
                :active="$activeTab === 'move'"
                wire:click="$set('activeTab', 'move')"
                icon="heroicon-o-arrows-right-left"
            >
                نقل طلبات
            </x-filament::tabs.item>
        </x-filament::tabs>

        @if ($activeTab === 'split')
            <form wire:submit.prevent class="space-y-6">
                {{ $this->splitForm }}

                <div class="flex flex-wrap gap-3">
                    {{ $this->previewSplitAction }}
                    {{ $this->executeSplitAction }}
                </div>
            </form>

            @if ($splitPreview)
                @include('filament.pages.partials.shift-transfer-preview', [
                    'preview' => $splitPreview,
                    'sourceTitle' => 'الوردية الأولى (حتى وقت القطع)',
                    'targetTitle' => 'الوردية الجديدة (من وقت القطع)',
                ])
            @endif
        @else
            <form wire:submit.prevent class="space-y-6">
                {{ $this->moveForm }}

                <div class="flex flex-wrap gap-3">
                    {{ $this->previewMoveAction }}
                    {{ $this->executeMoveAction }}
                </div>
            </form>

            @if ($movePreview)
                @include('filament.pages.partials.shift-transfer-preview', [
                    'preview' => $movePreview,
                    'sourceTitle' => 'الوردية المصدر',
                    'targetTitle' => 'الوردية الهدف',
                ])
            @endif
        @endif

        {{ $this->table }}
    </div>

    <x-filament-actions::modals />
</x-filament-panels::page>
