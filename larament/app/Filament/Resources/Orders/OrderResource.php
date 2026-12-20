<?php

namespace App\Filament\Resources\Orders;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\ReturnStatus;
use App\Filament\Components\Tables\OrderTableSearch;
use App\Filament\Resources\Orders\Pages\ListOrders;
use App\Filament\Resources\Orders\Pages\ViewOrder;
use App\Filament\Resources\Orders\RelationManagers\ItemsRelationManager;
use App\Filament\Resources\Orders\RelationManagers\KitchenItemsRelationManager;
use App\Filament\Resources\Orders\RelationManagers\OrderReturnsRelationManager;
use App\Filament\Resources\Orders\RelationManagers\OrderTimelineRelationManager;
use App\Filament\Resources\Orders\RelationManagers\PaymentsRelationManager;
use App\Models\ExternalOrder;
use App\Models\ExternalOrderItem;
use App\Models\KitchenTicket;
use App\Models\KitchenTicketItem;
use App\Models\KitchenTicketRound;
use App\Models\Order;
use App\Modules\Module;
use App\Orders\OrderTypeCatalog;
use App\Orders\PaymentMethodCatalog;
use App\Services\FeatureService;
use App\Support\LocalReports\LocalReportWindow;
use App\Support\ReportVisibility;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class OrderResource extends Resource
{
    protected static ?string $model = Order::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-shopping-cart';

    protected static ?string $navigationLabel = 'الطلبات';

    protected static ?string $modelLabel = 'طلب';

    protected static ?string $pluralModelLabel = 'الطلبات';

    protected static string|\UnitEnum|null $navigationGroup = 'إدارة المبيعات';

    protected static ?int $navigationSort = 1;

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                // This is a view-only resource, no form fields needed
            ]);
    }

    /**
     * Table number, kitchen notes and kitchen items belong to the Restaurant module.
     */
    private static function restaurantEnabled(): bool
    {
        return app(FeatureService::class)->moduleEnabled(Module::RESTAURANT);
    }

    public static function table(Table $table): Table
    {
        return $table
            // God-mode local-network window: only this month's rows over the LAN.
            ->modifyQueryUsing(fn ($query) => LocalReportWindow::scope($query, $query->qualifyColumn('created_at')))
            ->searchable(OrderTableSearch::searchableColumns())
            ->searchPlaceholder(OrderTableSearch::searchPlaceholder())
            ->columns([
                TextColumn::make('id')
                    ->label('الرقم المرجعي')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('order_number')
                    ->label('رقم الطلب')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('customer.name')
                    ->label('العميل')
                    ->searchable()
                    ->placeholder('غير محدد'),

                TextColumn::make('customer.phone')
                    ->label('رقم الهاتف')
                    ->searchable()
                    ->placeholder('غير محدد'),

                TextColumn::make('type')
                    ->label('نوع الطلب')
                    ->badge()
                    ->formatStateUsing(fn (mixed $state): string => app(OrderTypeCatalog::class)->display((string) $state)->label)
                    ->color(fn (mixed $state): string => app(OrderTypeCatalog::class)->display((string) $state)->color)
                    ->icon(fn (mixed $state): string => app(OrderTypeCatalog::class)->display((string) $state)->icon)
                    ->sortable(),

                OrderTableSearch::tableNumberColumn(),

                TextColumn::make('status')
                    ->label('حالة الطلب')
                    ->badge()
                    ->sortable(),

                TextColumn::make('payment_status')
                    ->label('حالة الدفع')
                    ->badge()
                    ->sortable(),

                TextColumn::make('return_status')
                    ->label('حالة الإرجاع')
                    ->badge()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: false),

                TextColumn::make('total')
                    ->label('الإجمالي')
                    ->money('EGP')
                    ->sortable(),

                TextColumn::make('payments_count')
                    ->label('عدد المدفوعات')
                    ->counts('payments')
                    ->sortable()
                    ->badge()
                    ->color('info'),

                TextColumn::make('user.name')
                    ->label('الكاشير')
                    ->placeholder('غير محدد'),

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

                ...OrderTableSearch::notesColumns(),

                TextColumn::make('created_at')
                    ->label('تاريخ الإنشاء')
                    ->dateTime('Y-m-d H:i')
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('type')
                    ->label('نوع الطلب')
                    ->options(fn (): array => app(OrderTypeCatalog::class)->options()),

                SelectFilter::make('status')
                    ->label('حالة الطلب')
                    ->options(OrderStatus::class),

                SelectFilter::make('payment_status')
                    ->label('حالة الدفع')
                    ->options(PaymentStatus::class),

                SelectFilter::make('return_status')
                    ->label('حالة الإرجاع')
                    ->options(ReturnStatus::class),

                SelectFilter::make('payment_method')
                    ->label('طريقة الدفع')
                    ->options(fn (): array => app(PaymentMethodCatalog::class)->options())
                    ->query(fn (Builder $query, array $data): Builder => $query->when(
                        $data['value'] ?? null,
                        fn (Builder $query, mixed $value): Builder => $query->whereHas(
                            'payments',
                            fn (Builder $payments): Builder => $payments->where('method', (string) $value),
                        ),
                    )),

                Filter::make('created_at')
                    ->label('تاريخ الإنشاء')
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
            ->recordActions([
                ViewAction::make()->label('عرض'),
            ])
            ->toolbarActions([
                // No bulk actions for view-only resource
            ])
            ->defaultSort('created_at', 'desc');
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('معلومات الطلب')
                    ->schema([
                        TextEntry::make('order_number')
                            ->label('رقم الطلب'),

                        TextEntry::make('type')
                            ->label('نوع الطلب')
                            ->badge()
                            ->formatStateUsing(fn (mixed $state): string => app(OrderTypeCatalog::class)->display((string) $state)->label)
                            ->color(fn (mixed $state): string => app(OrderTypeCatalog::class)->display((string) $state)->color)
                            ->icon(fn (mixed $state): string => app(OrderTypeCatalog::class)->display((string) $state)->icon),

                        TextEntry::make('status')
                            ->label('حالة الطلب')
                            ->badge(),

                        TextEntry::make('payment_status')
                            ->label('حالة الدفع')
                            ->badge(),

                        TextEntry::make('return_status')
                            ->label('حالة الإرجاع')
                            ->badge(),

                        TextEntry::make('dine_table_number')
                            ->visible(fn (): bool => self::restaurantEnabled())
                            ->label('رقم الطاولة')
                            ->placeholder('غير محدد'),

                        TextEntry::make('created_at')
                            ->label('تاريخ الإنشاء')
                            ->dateTime('Y-m-d H:i:s'),
                    ])
                    ->columns(2),

                Section::make('معلومات العميل')
                    ->schema([
                        TextEntry::make('customer.name')
                            ->label('اسم العميل')
                            ->placeholder('غير محدد'),

                        TextEntry::make('customer.phone')
                            ->label('رقم الهاتف')
                            ->placeholder('غير محدد'),

                        TextEntry::make('customer.address')
                            ->label('العنوان')
                            ->placeholder('غير محدد'),

                        TextEntry::make('customer.region')
                            ->label('المنطقة')
                            ->placeholder('غير محدد'),

                        IconEntry::make('customer.has_whatsapp')
                            ->label('واتساب')
                            ->boolean()
                            ->placeholder('غير محدد'),

                        TextEntry::make('customer.delivery_cost')
                            ->label('تكلفة التوصيل')
                            ->money('EGP')
                            ->placeholder('غير محدد'),
                    ])
                    ->columns(2)
                    ->collapsed()
                    ->collapsible(),

                Section::make('التفاصيل المالية')
                    ->schema([
                        TextEntry::make('sub_total')
                            ->label('المجموع الفرعي')
                            ->money('EGP'),

                        TextEntry::make('tax')
                            ->label('الضرائب')
                            ->money('EGP'),

                        TextEntry::make('service')
                            ->label('رسوم الخدمة')
                            ->money('EGP'),

                        TextEntry::make('discount')
                            ->label('الخصم')
                            ->money('EGP'),

                        TextEntry::make('total')
                            ->label('الإجمالي')
                            ->money('EGP')
                            ->weight('bold'),

                        TextEntry::make('total_paid')
                            ->label('المبلغ المدفوع')
                            ->money('EGP')
                            ->color('success'),

                        TextEntry::make('remaining_amount')
                            ->label('المبلغ المتبقي')
                            ->money('EGP')
                            ->color(fn ($record) => $record->remaining_amount > 0 ? 'danger' : 'success')
                            ->visible(fn ($record): bool => app(FeatureService::class)->deferredPaymentEnabled() || $record->remaining_amount > 0.005),

                        TextEntry::make('profit')
                            ->label('الربح')
                            ->money('EGP')
                            ->visible(fn (): bool => ReportVisibility::canViewProfit()),

                        TextEntry::make('total_refunded')
                            ->label('إجمالي المرتجع')
                            ->money('EGP')
                            ->color('danger')
                            ->visible(fn ($record) => $record->total_refunded > 0 && app(FeatureService::class)->returnsEnabled()),
                    ])
                    ->columns(3),

                Section::make('ملاحظات')
                    ->schema([
                        TextEntry::make('kitchen_notes')
                            ->visible(fn (): bool => self::restaurantEnabled())
                            ->label('ملاحظات المطبخ')
                            ->placeholder('لا توجد ملاحظات'),

                        TextEntry::make('order_notes')
                            ->label('ملاحظات الطلب')
                            ->placeholder('لا توجد ملاحظات'),
                    ])
                    ->columns(1)
                    ->collapsed()
                    ->collapsible(),

                Section::make('معلومات إضافية')
                    ->schema([
                        TextEntry::make('user.name')
                            ->label('الكاشير'),

                        TextEntry::make('driver.name')
                            ->label('السائق')
                            ->placeholder('غير محدد'),

                        TextEntry::make('shift.id')
                            ->label('رقم الوردية')
                            ->placeholder('غير محدد'),
                    ])
                    ->columns(3)
                    ->collapsed()
                    ->collapsible(),

                Section::make('معلومات الدفع عبر الويب')
                    ->schema([
                        TextEntry::make('web_payment_method')
                            ->label('طريقة الدفع')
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
                            }),

                        TextEntry::make('transaction_id')
                            ->label('رقم المعاملة')
                            ->state(fn ($record) => $record->web_preferences['transaction_id'] ?? 'غير محدد')
                            ->copyable()
                            ->copyMessage('تم نسخ رقم المعاملة')
                            ->copyMessageDuration(1500),
                    ])
                    ->columns(2)
                    ->collapsed()
                    ->collapsible()
                    ->visible(fn ($record) => ! empty($record->web_preferences)),

                Section::make('الطلبات الخارجية')
                    ->schema([
                        RepeatableEntry::make('externalOrders')
                            ->label('تفاصيل الطلبات الخارجية')
                            ->schema([
                                TextEntry::make('seller.name')
                                    ->label('البائع الخارجي'),
                                TextEntry::make('status')
                                    ->label('الحالة')
                                    ->formatStateUsing(fn (string $state): string => $state === 'cancelled' ? 'ملغي' : 'نشط')
                                    ->color(fn (string $state): string => $state === 'cancelled' ? 'danger' : 'success')
                                    ->badge(),
                                TextEntry::make('total')
                                    ->label('الإجمالي')
                                    ->money('EGP'),
                                TextEntry::make('items_summary')
                                    ->label('الأصناف')
                                    ->state(fn (ExternalOrder $record): string => $record->items
                                        ->map(fn (ExternalOrderItem $item): string => "{$item->name} × {$item->quantity}")
                                        ->join('، ') ?: '-'),
                            ])
                            ->columns(4),
                    ])
                    ->visible(fn (Order $record): bool => $record->externalOrders->isNotEmpty()),

                Section::make('أداء المطبخ وأوقات التحضير')
                    ->schema([
                        TextEntry::make('kitchenTicket.status')
                            ->label('حالة تذكرة المطبخ')
                            ->badge()
                            ->formatStateUsing(fn ($state) => match ($state instanceof \BackedEnum ? $state->value : (string) $state) {
                                'active' => 'قيد التحضير',
                                'done' => 'جاهز',
                                'cancelled' => 'ملغي',
                                default => (string) ($state instanceof \BackedEnum ? $state->value : ($state ?? 'غير محدد')),
                            })
                            ->color(fn ($state) => match ($state instanceof \BackedEnum ? $state->value : (string) $state) {
                                'done' => 'success',
                                'active' => 'primary',
                                'cancelled' => 'danger',
                                default => 'gray',
                            }),

                        TextEntry::make('kitchenTicket.first_sent_at')
                            ->label('وقت الإرسال الأول')
                            ->dateTime('Y-m-d H:i:s')
                            ->placeholder('غير محدد'),

                        TextEntry::make('kitchenTicket.done_at')
                            ->label('وقت الانتهاء')
                            ->dateTime('Y-m-d H:i:s')
                            ->placeholder('قيد التحضير'),

                        TextEntry::make('kitchen_duration')
                            ->label('إجمالي وقت المطبخ')
                            ->state(function (Order $record): string {
                                /** @var KitchenTicket|null $ticket */
                                $ticket = $record->kitchenTicket;
                                if (! $ticket) {
                                    return '-';
                                }
                                $seconds = 0;
                                foreach ($ticket->rounds as $round) {
                                    /** @var KitchenTicketRound $round */
                                    if ($round->ended_at) {
                                        $seconds += max(0, $round->ended_at->getTimestamp() - $round->started_at->getTimestamp());
                                    }
                                }

                                return sprintf('%02d:%02d', intdiv(max(0, (int) round((float) $seconds)), 60), max(0, (int) round((float) $seconds)) % 60);
                            })
                            ->color('info')
                            ->weight('semibold'),

                        TextEntry::make('delayed_items_count')
                            ->label('البنود المتأخرة')
                            ->state(function (Order $record): string {
                                $items = $record->kitchenItems;
                                $lateCount = $items->filter(fn (KitchenTicketItem $item): bool => $item->isLate())->count();

                                return $lateCount > 0 ? "{$lateCount} صنف متأخر" : 'لا توجد أصناف متأخرة';
                            })
                            ->badge()
                            ->color(function (Order $record): string {
                                $lateCount = $record->kitchenItems->filter(fn (KitchenTicketItem $item): bool => $item->isLate())->count();

                                return $lateCount > 0 ? 'danger' : 'success';
                            }),
                    ])
                    ->columns(3)
                    ->visible(fn (Order $record): bool => $record->kitchenTicket !== null),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            ItemsRelationManager::class,
            KitchenItemsRelationManager::class,
            PaymentsRelationManager::class,
            OrderReturnsRelationManager::class,
            OrderTimelineRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListOrders::route('/'),
            'view' => ViewOrder::route('/{record}'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with(['customer', 'user', 'driver', 'shift', 'payments', 'items', 'returns', 'externalOrders.seller', 'externalOrders.items', 'externalOrders.collections', 'kitchenTicket.rounds', 'kitchenItems']);
    }
}
