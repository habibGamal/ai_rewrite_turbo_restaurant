<?php

namespace App\Filament\Widgets;

use App\Models\Product;
use App\Services\FeatureService;
use App\Services\Reports\Inventory\InventoryInsightsReportService;
use App\Services\Reports\Inventory\InventoryReportFilters;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Filament\Widgets\Widget;

/**
 * The losses tab: loss per week, the items that lost the most (against the
 * recipe consumption for restaurants), items short in more than one count,
 * and slow-moving stock for retail.
 */
class InventoryLossesWidget extends Widget
{
    use InteractsWithPageFilters;

    protected static bool $isLazy = false;

    protected ?string $pollingInterval = null;

    protected string $view = 'filament.widgets.inventory-losses';

    protected int|string|array $columnSpan = 'full';

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $service = app(InventoryInsightsReportService::class);
        $filters = InventoryReportFilters::fromArray($this->pageFilters);

        $items = $service->topLossItems($filters);
        $repeated = $service->repeatedShortages($filters);
        $slowMoving = $service->retail() ? $service->slowMoving($filters) : null;

        $barcodes = null;
        if (app(FeatureService::class)->productBarcodesEnabled()) {
            $productIds = array_values(array_unique(array_merge(
                array_column($items, 'product_id'),
                array_column($repeated, 'product_id'),
                array_column($slowMoving ?? [], 'product_id'),
            )));
            $barcodes = $productIds === [] ? [] : Product::query()->whereIn('id', $productIds)->pluck('barcode', 'id')->all();
        }

        return [
            'trend' => $service->lossTrend($filters),
            'items' => $items,
            'reasons' => $service->wasteReasons($filters),
            'repeated' => $repeated,
            'restaurant' => $service->restaurant(),
            'slowMoving' => $slowMoving,
            'barcodes' => $barcodes,
            'slowDays' => InventoryInsightsReportService::SLOW_MOVING_DAYS,
            'ledgerFilters' => fn (int $productId): array => $filters->toLedgerFilters($productId),
        ];
    }
}
