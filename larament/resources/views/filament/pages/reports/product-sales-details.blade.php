<x-filament-panels::page>
    @php
        $filter = $this->getResolvedFilter();
        $props = [
            'productId' => $product->id,
            'shiftIds' => $filter['shiftIds'],
            'startDate' => $filter['startDate'],
            'endDate' => $filter['endDate'],
            'filterType' => $filter['filterType'],
            'terminal' => $filter['terminal'],
        ];
        $key = $product->id.'-'.$filter['terminal'];
    @endphp

    @if (\App\Services\Reports\ReportTerminalScope::tabs($filter['tabShiftIds']) !== [])
        <div class="mb-4">
            {{ $this->form }}
        </div>
    @endif

    <div class="space-y-6">
        @livewire(\App\Filament\Widgets\ProductDetailStatsWidget::class, $props, key('product-stats-'.$key))

        @livewire(\App\Filament\Widgets\ProductSalesTrendWidget::class, $props, key('product-trend-'.$key))

        <div class="grid grid-cols-1 gap-6 md:grid-cols-2">
            @livewire(\App\Filament\Widgets\ProductOrderTypeWidget::class, $props, key('product-types-'.$key))
            @livewire(\App\Filament\Widgets\ProductHourlyWidget::class, $props, key('product-hours-'.$key))
        </div>

        @livewire(\App\Filament\Widgets\ProductOrdersTableWidget::class, $props, key('product-orders-'.$key))
    </div>
</x-filament-panels::page>
