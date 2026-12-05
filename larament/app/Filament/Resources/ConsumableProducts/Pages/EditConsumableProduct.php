<?php

namespace App\Filament\Resources\ConsumableProducts\Pages;

use App\Filament\Actions\ProductDeleteGuard;
use App\Filament\Resources\ConsumableProducts\ConsumableProductResource;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;

class EditConsumableProduct extends EditRecord
{
    protected static string $resource = ConsumableProductResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
            ProductDeleteGuard::delete(),
        ];
    }
}
