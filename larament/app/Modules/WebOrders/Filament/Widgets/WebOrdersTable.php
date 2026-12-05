<?php

namespace App\Modules\WebOrders\Filament\Widgets;

use App\Enums\OrderBehavior;
use App\Enums\OrderStatus;
use App\Filament\Components\Tables\OrderTableSearch;
use App\Models\Order;
use App\Modules\WebOrders\Filament\Exports\WebOrdersExporter;
use App\Orders\OrderTypeCatalog;
use App\Orders\PaymentMethodCatalog;
use App\Services\PrintService;
use App\Support\ReportVisibility;
use Filament\Actions\Action;
use Filament\Actions\ExportAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget as BaseWidget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class WebOrdersTable extends BaseWidget
{
    protected static bool $isLazy = false;

    protected static ?string $pollingInterval = '30s';

    protected int|string|array $columnSpan = 'full';

    protected static ?string $heading = 'أوردرات الويب';

    protected $listeners = ['filterUpdate' => 'updateTableFilters'];

    /**
     * @param  array  $filter  like ['status' => 'completed']
     */
    public function updateTableFilters(array $filter): void
    {
        $key = array_key_first($filter);
        $value = $filter[$key];
        $this->resetTableFiltersForm();
        $this->tableFilters[$key]['value'] = $value;
    }

    public function table(Table $table): Table
    {
        $statuses = [
            OrderStatus::PENDING,
            OrderStatus::PROCESSING,
            OrderStatus::OUT_FOR_DELIVERY,
        ];

        $webTypeCodes = app(OrderTypeCatalog::class)->codesWithBehavior([
            OrderBehavior::WEB_TAKEAWAY,
            OrderBehavior::WEB_DELIVERY,
        ]);

        $query = Order::query()
            ->whereIn('type', $webTypeCodes)
            ->whereIn('status', $statuses)
            ->with(['customer', 'user', 'payments', 'driver']);

        return $table
            ->query($query)
            ->searchable(OrderTableSearch::searchableColumns())
            ->searchPlaceholder(OrderTableSearch::searchPlaceholder())
            ->headerActions([
                ExportAction::make()
                    ->label('تصدير الأوردرات')
                    ->icon('heroicon-o-arrow-down-tray')
                    ->color('success')
                    ->exporter(WebOrdersExporter::class)
                    ->extraAttributes([
                        'id' => 'web_orders_table',
                    ])
                    ->modifyQueryUsing(function (Builder $query) use ($statuses) {
                        return $query->where('type', 'delivery')
                            ->whereIn('status', $statuses)
                            ->with(['customer', 'user', 'payments', 'driver']);
                    })
                    ->fileName(fn () => 'web-orders-'.now()->format('Y-m-d-H-i-s').'.xlsx'),
            ])
            ->columns([
                TextColumn::make('id')
                    ->label('الرقم المرجعي')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('order_number')
                    ->label('رقم الطلب')
                    ->searchable()
                    ->sortable()
                    ->weight('medium')
                    ->color('primary'),

                TextColumn::make('status')
                    ->label('الحالة')
                    ->badge(),

                TextColumn::make('customer.name')
                    ->label('العميل')
                    ->searchable()
                    ->default('غير محدد')
                    ->color('gray'),

                TextColumn::make('customer.phone')
                    ->label('رقم الهاتف')
                    ->searchable()
                    ->default('غير محدد')
                    ->toggleable(),

                TextColumn::make('web_payment_method')
                    ->label('طريقة الدفع (ويب)')
                    ->state(function ($record) {
                        $method = $record->web_preferences['payment_method'] ?? null;

                        return match ($method) {
                            'cash' => 'كاش',
                            'card' => 'فيزا',
                            'talabat_card' => 'بطاقة طلبات',
                            default => 'غير محدد'
                        };
                    })
                    ->badge()
                    ->color(fn ($state) => match ($state) {
                        'كاش' => 'success',
                        'فيزا' => 'info',
                        'بطاقة طلبات' => 'warning',
                        default => 'gray'
                    })
                    ->toggleable(),

                TextColumn::make('transaction_id')
                    ->label('رقم المعاملة')
                    ->state(fn ($record) => $record->web_preferences['transaction_id'] ?? 'غير محدد')
                    ->searchable(query: function (Builder $query, string $search): Builder {
                        return $query->where('web_preferences->transaction_id', 'like', "%{$search}%");
                    })
                    ->copyable()
                    ->copyMessage('تم نسخ رقم المعاملة')
                    ->copyMessageDuration(1500)
                    ->toggleable(),

                TextColumn::make('driver.name')
                    ->label('السائق')
                    ->searchable()
                    ->default('غير محدد')
                    ->color('info')
                    ->toggleable(),

                TextColumn::make('sub_total')
                    ->label('المجموع الفرعي')
                    ->numeric(decimalPlaces: 2)
                    ->suffix(' جنيه')
                    ->alignCenter(),

                TextColumn::make('tax')
                    ->label('الضريبة')
                    ->numeric(decimalPlaces: 2)
                    ->suffix(' جنيه')
                    ->alignCenter()
                    ->toggleable(),

                TextColumn::make('service')
                    ->label('الخدمة')
                    ->numeric(decimalPlaces: 2)
                    ->suffix(' جنيه')
                    ->alignCenter()
                    ->toggleable(),

                TextColumn::make('discount')
                    ->label('الخصم')
                    ->numeric(decimalPlaces: 2)
                    ->suffix(' جنيه')
                    ->color('danger')
                    ->alignCenter()
                    ->toggleable(),

                TextColumn::make('total')
                    ->label('الإجمالي')
                    ->numeric(decimalPlaces: 2)
                    ->suffix(' جنيه')
                    ->color('success')
                    ->weight('bold')
                    ->alignCenter(),

                TextColumn::make('profit')
                    ->label('الربح')
                    ->numeric(decimalPlaces: 2)
                    ->suffix(' جنيه')
                    ->color('success')
                    ->alignCenter()
                    ->toggleable()
                    ->visible(fn (): bool => ReportVisibility::canViewProfit()),

                TextColumn::make('payments')
                    ->label('طرق الدفع')
                    ->state(fn (Order $record): string => app(PaymentMethodCatalog::class)->formatPaymentsSummary($record->payments))
                    ->color('primary')
                    ->toggleable(),

                ...$this->dynamicWebPaymentColumns($webTypeCodes, $statuses),

                TextColumn::make('user.name')
                    ->label('الموظف')
                    ->searchable()
                    ->color('gray')
                    ->toggleable(),

                OrderTableSearch::tableNumberColumn(hiddenByDefault: true),

                ...OrderTableSearch::notesColumns(),

                TextColumn::make('created_at')
                    ->label('وقت الإنشاء')
                    ->dateTime('d/m/Y H:i')
                    ->color('gray')
                    ->alignCenter()
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label('الحالة')
                    ->options([
                        OrderStatus::PENDING->value => OrderStatus::PENDING->label(),
                        OrderStatus::PROCESSING->value => OrderStatus::PROCESSING->label(),
                        OrderStatus::OUT_FOR_DELIVERY->value => OrderStatus::OUT_FOR_DELIVERY->label(),
                    ]),

                SelectFilter::make('web_payment_method')
                    ->label('طريقة الدفع (ويب)')
                    ->options([
                        'cash' => 'كاش',
                        'card' => 'فيزا',
                        'talabat_card' => 'بطاقة طلبات',
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return $query->when(
                            $data['value'],
                            fn (Builder $query, $value): Builder => $query->where('web_preferences->payment_method', $value)
                        );
                    }),

                SelectFilter::make('payment_method')
                    ->label('طريقة الدفع')
                    ->options(fn (): array => app(PaymentMethodCatalog::class)->options())
                    ->query(function (Builder $query, array $data): Builder {
                        return $query->when(
                            $data['value'],
                            fn (Builder $query, $value): Builder => $query->whereHas('payments', function (Builder $subQuery) use ($value) {
                                $subQuery->where('method', $value);
                            })
                        );
                    }),

                TernaryFilter::make('has_discount')
                    ->label('يحتوي على خصم')
                    ->queries(
                        true: fn (Builder $query) => $query->where('discount', '>', 0),
                        false: fn (Builder $query) => $query->where('discount', '<=', 0),
                        blank: fn (Builder $query) => $query,
                    ),

                Filter::make('created_at')
                    ->schema([
                        DatePicker::make('created_from')
                            ->label('من تاريخ'),
                        DatePicker::make('created_until')
                            ->label('إلى تاريخ'),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return $query
                            ->when(
                                $data['created_from'],
                                fn (Builder $query, $date): Builder => $query->whereDate('created_at', '>=', $date),
                            )
                            ->when(
                                $data['created_until'],
                                fn (Builder $query, $date): Builder => $query->whereDate('created_at', '<=', $date),
                            );
                    }),
            ])
            ->defaultSort('created_at', 'desc')
            ->striped()
            ->paginated([10, 25, 50, 100])
            ->poll('30s')
            ->emptyStateHeading('لا توجد أوردرات')
            ->emptyStateDescription('لم يتم العثور على أي أوردرات ويب.')
            ->emptyStateIcon('heroicon-o-shopping-cart')
            ->recordActions([
                ViewAction::make()
                    ->label('عرض')
                    ->icon('heroicon-o-eye')
                    ->url(fn (Order $record): string => route('filament.admin.resources.orders.view', $record))
                    ->openUrlInNewTab(),
                Action::make('print')
                    ->label('طباعة')
                    ->icon('heroicon-o-printer')
                    ->color('primary')
                    ->action(function ($record) {
                        app(PrintService::class)->printOrderReceipt($record, []);
                    }),
            ])
            ->recordAction(ViewAction::class)
            ->recordUrl(fn (Order $record): string => route('filament.admin.resources.orders.view', $record))
            ->toolbarActions([]);
    }

    /**
     * @param  list<string>  $webTypeCodes
     * @param  list<OrderStatus>  $statuses
     * @return list<TextColumn>
     */
    private function dynamicWebPaymentColumns(array $webTypeCodes, array $statuses): array
    {
        $usedCodes = DB::table('payments')
            ->join('orders', 'orders.id', '=', 'payments.order_id')
            ->whereIn('orders.type', $webTypeCodes)
            ->whereIn('orders.status', array_map(fn (OrderStatus $status): string => $status->value, $statuses))
            ->distinct()
            ->pluck('payments.method')
            ->map(fn (mixed $code): string => (string) $code)
            ->all();

        $methods = app(PaymentMethodCatalog::class)->summarizeAmounts([], $usedCodes);
        $reserved = [
            'id', 'order_number', 'status', 'customer.name', 'customer.phone',
            'web_payment_method', 'transaction_id', 'driver.name', 'sub_total',
            'tax', 'service', 'discount', 'total', 'profit', 'payments',
            'user.name', 'dine_table_number', 'order_notes', 'kitchen_notes', 'created_at',
        ];

        $columns = [];
        foreach ($methods as $method) {
            $code = (string) $method['code'];
            $columnName = in_array($code, $reserved, true) ? 'payment_method_'.$code : $code;

            $columns[] = TextColumn::make($columnName)
                ->label('مدفوع '.$method['label'])
                ->state(function (Order $record) use ($code): string {
                    $amount = (float) $record->payments
                        ->where('method', $code)
                        ->sum('amount');

                    return $amount > 0 ? number_format($amount, 2).' جنيه' : 'غير محدد';
                })
                ->color('primary')
                ->toggleable();
        }

        return $columns;
    }
}
