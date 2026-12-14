<?php

namespace App\Filament\Exports;

use App\Models\Product;
use Filament\Actions\Exports\ExportColumn;
use Filament\Actions\Exports\Exporter;
use Filament\Actions\Exports\Models\Export;

class CashierItemsSummaryTableExporter extends Exporter
{
    protected static ?string $model = Product::class;

    public static function getColumns(): array
    {
        return [
            ExportColumn::make('item_name')
                ->label('اسم الصنف')
                ->state(fn (Product $record): string => (string) ($record->getAttribute('item_name') ?? $record->name ?? '—')),

            ExportColumn::make('category_name')
                ->label('التصنيف')
                ->state(fn (Product $record): string => (string) ($record->getAttribute('category_name') ?? 'غير مصنف')),

            ExportColumn::make('items_sold_count')
                ->label('الكمية المباعة')
                ->state(fn (Product $record): float => (float) ($record->getAttribute('items_sold_count') ?? 0)),

            ExportColumn::make('items_sold_value')
                ->label('قيمة المباع (ج.م)')
                ->state(fn (Product $record): string => number_format((float) ($record->getAttribute('items_sold_value') ?? 0), 2)),

            ExportColumn::make('items_removed_count')
                ->label('الكمية المحذوفة')
                ->state(fn (Product $record): float => (float) ($record->getAttribute('items_removed_count') ?? 0)),

            ExportColumn::make('items_removed_value')
                ->label('قيمة المحذوف (ج.م)')
                ->state(fn (Product $record): string => number_format((float) ($record->getAttribute('items_removed_value') ?? 0), 2)),

            ExportColumn::make('net_quantity')
                ->label('صافي الكمية')
                ->state(fn (Product $record): float => (float) ($record->getAttribute('net_quantity') ?? 0)),

            ExportColumn::make('net_value')
                ->label('صافي القيمة (ج.م)')
                ->state(fn (Product $record): string => number_format((float) ($record->getAttribute('net_value') ?? 0), 2)),
        ];
    }

    public static function getCompletedNotificationBody(Export $export): string
    {
        $body = 'تم إكمال تصدير ملخص الأصناف المباعة والمحذوفة وتم تصدير '.number_format($export->successful_rows).' صنف.';

        if ($failedRowsCount = $export->getFailedRowsCount()) {
            $body .= ' فشل في تصدير '.number_format($failedRowsCount).' صنف.';
        }

        return $body;
    }
}
