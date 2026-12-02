<?php

namespace App\Filament\Resources\PaymentMethods;

use App\Filament\Resources\PaymentMethods\Pages\CreatePaymentMethod;
use App\Filament\Resources\PaymentMethods\Pages\EditPaymentMethod;
use App\Filament\Resources\PaymentMethods\Pages\ListPaymentMethods;
use App\Models\PaymentMethod;
use App\Orders\OrderBehaviorRegistry;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

class PaymentMethodResource extends Resource
{
    protected static ?string $model = PaymentMethod::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-credit-card';

    protected static string|\UnitEnum|null $navigationGroup = 'إدارة المبيعات';

    protected static ?int $navigationSort = 5;

    protected static ?string $slug = 'payment-methods';

    public static function getModelLabel(): string
    {
        return 'طريقة دفع';
    }

    public static function getPluralModelLabel(): string
    {
        return 'طرق الدفع';
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('code')
                    ->label('الكود')
                    ->nullable()
                    ->maxLength(50)
                    ->regex(PaymentMethod::CODE_REGEX)
                    ->unique(ignoreRecord: true)
                    ->disabled(fn (string $operation): bool => $operation === 'edit')
                    ->dehydrated(fn (string $operation): bool => $operation === 'create')
                    ->helperText('اتركه فارغاً لتوليد كود تلقائي، أو أدخل كوداً بحروف إنجليزية صغيرة وأرقام وشرطات سفلية يبدأ بحرف. لا يمكن تعديله بعد الإنشاء.'),

                TextInput::make('label')
                    ->label('الاسم')
                    ->required()
                    ->maxLength(255),

                Grid::make(2)
                    ->schema([
                        TextInput::make('sort_order')
                            ->label('الترتيب')
                            ->integer()
                            ->minValue(0)
                            ->default(fn (): int => ((int) (PaymentMethod::query()->max('sort_order') ?? 0)) + 1),

                        Toggle::make('is_active')
                            ->label('نشط')
                            ->default(true)
                            ->inline(false)
                            ->disabled(fn (?PaymentMethod $record): bool => (bool) $record?->is_protected)
                            ->dehydrated(fn (?PaymentMethod $record): bool => ! (bool) $record?->is_protected)
                            ->helperText(fn (?PaymentMethod $record): ?string => $record?->is_protected
                                ? 'طرق الدفع الأساسية نشطة دائماً ولا يمكن تعطيلها.'
                                : null),
                    ]),

                CheckboxList::make('orderTypes')
                    ->label('أنواع الطلبات المسموح بها')
                    ->helperText('اتركها فارغة لإتاحة طريقة الدفع لجميع أنواع الطلبات، أو اختر أنواعاً محددة لتقييد الظهور.')
                    ->relationship('orderTypes', 'label', function (Builder $query): Builder {
                        $hidden = app(OrderBehaviorRegistry::class)->unavailableCodes();

                        return $query
                            ->when($hidden !== [], fn (Builder $q): Builder => $q->whereNotIn('behavior', $hidden))
                            ->orderBy('id');
                    })
                    ->columns(3)
                    ->columnSpanFull(),
            ]);
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with('orderTypes');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('sort_order')
                    ->label('الترتيب')
                    ->sortable(),

                TextColumn::make('code')
                    ->label('الكود')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('label')
                    ->label('الاسم')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('orderTypes.label')
                    ->label('أنواع الطلبات')
                    ->badge()
                    ->placeholder('جميع أنواع الطلبات'),

                IconColumn::make('is_active')
                    ->label('نشط')
                    ->boolean(),

                IconColumn::make('is_protected')
                    ->label('محمي')
                    ->boolean(),
            ])
            ->reorderable('sort_order')
            ->defaultSort('sort_order')
            ->filters([
                TernaryFilter::make('is_active')->label('نشط'),
            ])
            ->recordActions([
                EditAction::make(),
                Action::make('toggle_active')
                    ->label(fn (PaymentMethod $record): string => $record->is_active ? 'أرشفة' : 'تفعيل')
                    ->icon(fn (PaymentMethod $record): string => $record->is_active ? 'heroicon-o-archive-box' : 'heroicon-o-check-circle')
                    ->color(fn (PaymentMethod $record): string => $record->is_active ? 'warning' : 'success')
                    ->requiresConfirmation()
                    ->visible(fn (PaymentMethod $record): bool => $record->canBeDeactivated() && Gate::allows('update', $record))
                    ->action(fn (PaymentMethod $record) => $record->update(['is_active' => ! $record->is_active])),
                DeleteAction::make()
                    ->visible(fn (PaymentMethod $record): bool => $record->canBeDeleted()),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPaymentMethods::route('/'),
            'create' => CreatePaymentMethod::route('/create'),
            'edit' => EditPaymentMethod::route('/{record}/edit'),
        ];
    }
}
