<?php

namespace App\Filament\Resources\CaptainDevices;

use App\Filament\Resources\CaptainDevices\Pages\ListCaptainDevices;
use App\Filament\Traits\BelongsToModule;
use App\Models\CaptainDevice;
use App\Modules\ModuleScreens;
use Filament\Actions\DeleteAction;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/**
 * Devices marked as captain stations («أجهزة الكابتن»). Marking is done from
 * the cashier screen of the device itself; here a manager only sees the list
 * and removes a station remotely. Hidden (404) while captain mode is off, see
 * ModuleScreens; shown only to users holding «إدارة أجهزة الكابتن».
 */
class CaptainDeviceResource extends Resource
{
    use BelongsToModule;

    protected static ?string $model = CaptainDevice::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-device-tablet';

    protected static string|\UnitEnum|null $navigationGroup = 'إدارة النظام';

    protected static ?int $navigationSort = 21;

    protected static ?string $recordTitleAttribute = 'name';

    public static function shouldRegisterNavigation(): bool
    {
        return ModuleScreens::allows(static::class) && parent::shouldRegisterNavigation();
    }

    public static function getModelLabel(): string
    {
        return 'جهاز كابتن';
    }

    public static function getPluralModelLabel(): string
    {
        return 'أجهزة الكابتن';
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->emptyStateHeading('لا توجد أجهزة كابتن')
            ->emptyStateDescription('افتح شاشة الكاشير على الجهاز واضغط «جعل هذا الجهاز جهاز كابتن».')
            ->columns([
                TextColumn::make('name')->label('الجهاز')->limit(60)->searchable(),
                TextColumn::make('creator.name')->label('حدده')->placeholder('—'),
                TextColumn::make('last_seen_at')->label('آخر استخدام')->since()->placeholder('—')->sortable(),
                TextColumn::make('created_at')->label('تاريخ التحديد')->dateTime()->sortable(),
            ])
            ->recordActions([
                DeleteAction::make()
                    ->label('إزالة')
                    ->modalHeading('إزالة جهاز الكابتن')
                    ->modalDescription('سيعود الجهاز إلى السلوك المعتاد: تطلب شاشة الكاشير تسجيل الدخول.'),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCaptainDevices::route('/'),
        ];
    }
}
