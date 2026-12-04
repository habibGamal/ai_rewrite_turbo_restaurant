<?php

namespace App\Filament\Resources\Stocktakings\Pages;

use App\Filament\Resources\Stocktakings\StocktakingResource;
use App\Models\StocktakingItem;
use App\Services\Resources\StocktakingCalculatorService;
use Filament\Resources\Pages\CreateRecord;

class CreateStocktaking extends CreateRecord
{
    protected static string $resource = StocktakingResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        // Calculate the total from items
        if (isset($data['items']) && is_array($data['items'])) {
            $data['total'] = StocktakingCalculatorService::calculateStocktakingTotal($data['items']);
        }

        $data['total'] ??= 0;

        return $data;
    }

    /**
     * Items are saved through the relationship (their totals computed on the server, also
     * for a blind count), so the header total is taken from the saved items.
     */
    protected function afterCreate(): void
    {
        $record = $this->getRecord();
        $record->update(['total' => StocktakingItem::query()->where('stocktaking_id', $record->getKey())->sum('total')]);
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
