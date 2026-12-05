<?php

namespace App\Modules\Manufacturing\Filament\Resources\RawMaterialProducts\Pages;

use App\Filament\Actions\ProductDeleteGuard;
use App\Modules\Manufacturing\Filament\Resources\RawMaterialProducts\RawMaterialProductResource;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;

class EditRawMaterialProduct extends EditRecord
{
    protected static string $resource = RawMaterialProductResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
            ProductDeleteGuard::delete(),
        ];
    }
}
