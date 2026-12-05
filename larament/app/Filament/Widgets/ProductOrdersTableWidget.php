<?php

namespace App\Filament\Widgets;

use App\Filament\Components\Tables\OrderTableSearch;
use App\Filament\Widgets\Concerns\ProductDetailWidget;
use App\Models\OrderItem;
use App\Services\Reports\OrderLineSales;
use App\Services\Reports\ReportOrderTypesService;
use App\Support\ReportVisibility;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget as BaseWidget;

class ProductOrdersTableWidget extends BaseWidget
{
    use ProductDetailWidget;

    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    protected static ?string $heading = 'الطلبات التي تحتوي على المنتج';

    public function table(Table $table): Table
    {
        $idsQuery = $this->details()->itemIdsQuery(...$this->scope());

        return $table
            ->query(
                OrderItem::query()
                    ->with(['order.customer'])
                    ->join('orders', 'orders.id', '=', 'order_items.order_id')
                    ->tap(fn ($q) => OrderLineSales::joinItemDiscountFlag($q))
                    ->whereIn('order_items.id', $idsQuery)
                    ->select([
                        'order_items.*',
                        'orders.order_number as order_number',
                        'orders.type as order_type',
                        'orders.dine_table_number as dine_table_number',
                        'orders.order_notes as order_notes',
                        'orders.kitchen_notes as kitchen_notes',
                        'orders.created_at as ordered_at',
                    ])
                    ->selectRaw(OrderLineSales::netSql().' as line_net')
                    ->selectRaw(OrderLineSales::profitSql().' as line_profit')
            )
            ->searchable(OrderTableSearch::joinedOrderSearchableColumns(
                ordersTable: 'orders',
                itemNotesColumn: 'order_items.notes',
                includeOrderNumber: true,
            ))
            ->searchPlaceholder(OrderTableSearch::searchPlaceholder())
            ->columns([
                TextColumn::make('order_number')
                    ->label('رقم الطلب')
                    ->sortable(query: fn ($query, string $direction) => $query->orderBy('orders.order_number', $direction)),
                TextColumn::make('ordered_at')
                    ->label('التاريخ')
                    ->dateTime('Y-m-d H:i')
                    ->sortable(query: fn ($query, string $direction) => $query->orderBy('orders.created_at', $direction)),
                TextColumn::make('order_type')
                    ->label('نوع الطلب')
                    ->formatStateUsing(fn (?string $state): string => $state === null ? '' : app(ReportOrderTypesService::class)->label($state)),
                TextColumn::make('order.customer.name')
                    ->label('العميل')
                    ->placeholder('—')
                    ->toggleable(),
                OrderTableSearch::tableNumberColumn(),
                TextColumn::make('quantity')->label('الكمية')->numeric()->sortable(),
                TextColumn::make('price')->label('سعر الوحدة')->money('EGP'),
                TextColumn::make('total')->label('إجمالي الصنف قبل الخصم')->money('EGP')->sortable(),
                TextColumn::make('line_net')->label('بعد الخصم')->money('EGP'),
                TextColumn::make('line_profit')
                    ->label('الربح')
                    ->money('EGP')
                    ->visible(fn (): bool => ReportVisibility::canViewProfit()),
                ...OrderTableSearch::notesColumns(),
                TextColumn::make('notes')
                    ->label('ملاحظات الصنف')
                    ->limit(30)
                    ->tooltip(fn (mixed $state): ?string => filled($state) ? (string) $state : null)
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('orders.created_at', 'desc')
            ->paginated([10, 25, 50])
            ->striped();
    }
}
