<?php

namespace App\Filament\Components\Tables;

use App\Services\FeatureService;
use Filament\Actions\Exports\ExportColumn;
use Filament\Tables\Columns\TextColumn;

/**
 * Shared «الباركود» column for product report tables and their exporters.
 * Hidden everywhere (including the column manager and exports) when the
 * vendor-owned `product_barcodes` feature is off.
 */
final class ProductBarcodeColumn
{
    public static function enabled(): bool
    {
        return app(FeatureService::class)->productBarcodesEnabled();
    }

    public static function make(string $name = 'barcode'): TextColumn
    {
        return TextColumn::make($name)
            ->label('الباركود')
            ->placeholder('—')
            ->copyable()
            ->extraAttributes(['dir' => 'ltr'])
            ->visible(fn (): bool => self::enabled());
    }

    /**
     * @return list<ExportColumn>
     */
    public static function exportWhenEnabled(string $name = 'barcode'): array
    {
        if (! self::enabled()) {
            return [];
        }

        return [
            ExportColumn::make($name)
                ->label('الباركود')
                ->formatStateUsing(fn ($state): string => filled($state) ? (string) $state : '—'),
        ];
    }
}
