<?php

namespace App\Filament\Resources\PaymentMethods\Pages;

use App\Filament\Resources\PaymentMethods\PaymentMethodResource;
use App\Models\PaymentMethod;
use App\Orders\PaymentMethodCatalog;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditPaymentMethod extends EditRecord
{
    protected static string $resource = PaymentMethodResource::class;

    protected function getHeaderActions(): array
    {
        /** @var PaymentMethod $record */
        $record = $this->getRecord();

        if (! $record->canBeDeleted()) {
            return [];
        }

        return [
            DeleteAction::make(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        /** @var PaymentMethod $record */
        $record = $this->getRecord();

        $data['code'] = $record->code;
        $data['is_protected'] = $record->is_protected;

        if ($record->is_protected) {
            $data['is_active'] = true;
        }

        return $data;
    }

    protected function afterSave(): void
    {
        app(PaymentMethodCatalog::class)->flush();
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
