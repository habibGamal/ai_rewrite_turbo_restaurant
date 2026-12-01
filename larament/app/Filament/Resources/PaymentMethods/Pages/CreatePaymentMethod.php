<?php

namespace App\Filament\Resources\PaymentMethods\Pages;

use App\Filament\Resources\PaymentMethods\PaymentMethodResource;
use App\Models\PaymentMethod;
use App\Orders\PaymentMethodCatalog;
use Filament\Resources\Pages\CreateRecord;

class CreatePaymentMethod extends CreateRecord
{
    protected static string $resource = PaymentMethodResource::class;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        if (! is_string($data['code'] ?? null) || trim($data['code']) === '') {
            $label = is_string($data['label'] ?? null) ? $data['label'] : null;
            $data['code'] = PaymentMethod::generateUniqueCode($label);
        }

        if (! isset($data['sort_order']) || $data['sort_order'] === '') {
            $data['sort_order'] = ((int) (PaymentMethod::query()->max('sort_order') ?? 0)) + 1;
        }

        $data['is_protected'] = false;

        return $data;
    }

    protected function afterCreate(): void
    {
        app(PaymentMethodCatalog::class)->flush();
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
