<?php

namespace App\Filament\Exports;

use App\Models\OrderItemChange;
use Filament\Actions\Exports\ExportColumn;
use Filament\Actions\Exports\Exporter;
use Filament\Actions\Exports\Models\Export;

class CashierDetailRemovedItemsTableExporter extends Exporter
{
    protected static ?string $model = OrderItemChange::class;

    public static function getColumns(): array
    {
        return [
            ExportColumn::make('item_name')
                ->label('اسم الصنف')
                ->state(fn (OrderItemChange $record): string => (string) ($record->getAttribute('item_name') ?? '—')),

            ExportColumn::make('removals_count')
                ->label('عدد مرات الحذف')
                ->state(fn (OrderItemChange $record): int => (int) ($record->getAttribute('removals_count') ?? 0)),

            ExportColumn::make('removed_quantity')
                ->label('إجمالي الكمية المحذوفة')
                ->state(fn (OrderItemChange $record): float => (float) ($record->getAttribute('removed_quantity') ?? 0)),

            ExportColumn::make('removed_value')
                ->label('إجمالي قيمة المحذوف (ج.م)')
                ->state(fn (OrderItemChange $record): string => number_format((float) ($record->getAttribute('removed_value') ?? 0), 2)),
        ];
    }

    public static function getCompletedNotificationBody(Export $export): string
    {
        $body = 'تم إكمال تصدير ملخص الأصناف المحذوفة للكاشير وتم تصدير '.number_format($export->successful_rows).' صنف.';

        if ($failedRowsCount = $export->getFailedRowsCount()) {
            $body .= ' فشل في تصدير '.number_format($failedRowsCount).' صنف.';
        }

        return $body;
    }
}
