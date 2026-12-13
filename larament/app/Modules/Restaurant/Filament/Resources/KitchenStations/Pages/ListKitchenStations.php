<?php

namespace App\Modules\Restaurant\Filament\Resources\KitchenStations\Pages;

use App\Filament\Pages\Settings;
use App\Modules\Restaurant\Filament\Resources\KitchenStations\KitchenStationResource;
use App\Modules\Wording;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListKitchenStations extends ListRecords
{
    protected static string $resource = KitchenStationResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Settings::tabLink(Settings::TAB_KDS, Wording::text('إعدادات شاشة المطبخ')),
            CreateAction::make(),
        ];
    }
}
