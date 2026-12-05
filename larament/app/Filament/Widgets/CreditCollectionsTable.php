<?php

namespace App\Filament\Widgets;

use App\Filament\Components\Tables\OrderTableSearch;
use App\Filament\Widgets\Concerns\ScopesReportToTerminal;
use App\Models\Order;
use App\Models\Payment;
use App\Orders\PaymentMethodCatalog;
use App\Services\FeatureService;
use App\Services\ShiftsReportService;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Filament\Widgets\TableWidget as BaseWidget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * "تحصيلات الآجل": money taken in the report's shifts for orders that belong to other shifts.
 * Its total equals the "تحصيلات آجل سابقة" card, so every payment card can be traced to a row.
 */
abstract class CreditCollectionsTable extends BaseWidget
{
    use InteractsWithPageFilters;
    use ScopesReportToTerminal;

    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    protected static ?string $heading = 'تحصيلات الآجل من شفتات أخرى';

    protected ShiftsReportService $shiftsReportService;

    public static function canView(): bool
    {
        return app(FeatureService::class)->deferredPaymentEnabled() && parent::canView();
    }

    public function boot(): void
    {
        $this->shiftsReportService = app(ShiftsReportService::class);
    }

    /**
     * The shifts this report covers; null when there is nothing to show.
     */
    abstract protected function reportScope(): ?QueryBuilder;

    public function table(Table $table): Table
    {
        $this->reportTerminal();

        $scope = $this->reportScope();

        $query = $this->reportTerminal()->money(Payment::query(), 'payments.terminal_session_id')->with(['order.customer', 'order.shift', 'order.payments', 'shift']);

        if ($scope === null) {
            $query->whereRaw('1 = 0');
        } else {
            $query->whereIn('payments.shift_id', clone $scope)
                ->whereHas('order', fn (Builder $order) => $order->whereNotIn('orders.shift_id', clone $scope));
        }

        return $table
            ->query($query)
            ->searchable(OrderTableSearch::searchableColumns(orderRelation: 'order', includeOrderNumber: true))
            ->searchPlaceholder(OrderTableSearch::searchPlaceholder())
            ->extraAttributes(['id' => 'credit_collections_table', 'style' => 'scroll-margin-top: 5rem'])
            ->description('مبالغ تم تحصيلها في هذا التقرير عن طلبات بيعت في شفتات أخرى (الدفع الآجل)')
            ->columns([
                TextColumn::make('order.id')
                    ->label('الرقم المرجعي')
                    ->searchable(),

                TextColumn::make('order.order_number')
                    ->label('رقم الطلب')
                    ->weight('medium')
                    ->color('primary'),

                TextColumn::make('order.shift.start_at')
                    ->label('شفت البيع')
                    ->dateTime('d/m/Y H:i')
                    ->color('gray'),

                TextColumn::make('order.customer.name')
                    ->label('العميل')
                    ->default('غير محدد')
                    ->searchable(),

                TextColumn::make('order.total')
                    ->label('إجمالي الطلب')
                    ->numeric(decimalPlaces: 2)
                    ->suffix(' جنيه')
                    ->alignCenter(),

                TextColumn::make('amount')
                    ->label('المبلغ المحصل')
                    ->numeric(decimalPlaces: 2)
                    ->suffix(' جنيه')
                    ->color('success')
                    ->weight('bold')
                    ->alignCenter()
                    ->summarize(Sum::make()->label('الإجمالي')->numeric(decimalPlaces: 2)),

                TextColumn::make('method')
                    ->label('طريقة الدفع')
                    ->badge()
                    ->formatStateUsing(fn (mixed $state): string => $state !== null ? app(PaymentMethodCatalog::class)->labelFor((string) $state) : '-')
                    ->color(fn (mixed $state): string => $state !== null ? app(PaymentMethodCatalog::class)->badgeColorFor((string) $state) : 'gray'),

                TextColumn::make('remaining_now')
                    ->label('المتبقي الآن')
                    ->state(function (Payment $record): float {
                        $order = $record->order;

                        if (! $order instanceof Order) {
                            return 0.0;
                        }

                        return max(0.0, round((float) $order->total - (float) $order->payments->sum('amount'), 2));
                    })
                    ->numeric(decimalPlaces: 2)
                    ->suffix(' جنيه')
                    ->color(fn (mixed $state): string => (float) $state > 0 ? 'danger' : 'gray')
                    ->alignCenter(),

                TextColumn::make('shift.start_at')
                    ->label('شفت التحصيل')
                    ->dateTime('d/m/Y H:i')
                    ->color('gray')
                    ->toggleable(),

                OrderTableSearch::tableNumberColumn('order.dine_table_number', hiddenByDefault: true),

                ...OrderTableSearch::notesColumns('order.order_notes', 'order.kitchen_notes'),

                TextColumn::make('created_at')
                    ->label('وقت التحصيل')
                    ->dateTime('d/m/Y H:i')
                    ->color('gray')
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('method')
                    ->label('طريقة الدفع')
                    ->options(fn (): array => app(PaymentMethodCatalog::class)->options()),
            ])
            ->defaultSort('created_at', 'desc')
            ->striped()
            ->paginated([10, 25, 50])
            ->emptyStateHeading('لا توجد تحصيلات آجل')
            ->emptyStateDescription('لم يتم تحصيل أي مبالغ عن طلبات من شفتات أخرى.')
            ->emptyStateIcon('heroicon-o-banknotes')
            ->recordUrl(fn (Payment $record): ?string => $record->order_id
                ? route('filament.admin.resources.orders.view', $record->order_id)
                : null)
            ->openRecordUrlInNewTab();
    }
}
