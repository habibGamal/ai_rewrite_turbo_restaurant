<?php

namespace App\Observers;

use App\Models\PaymentMethod;
use App\Orders\PaymentMethodCatalog;

class PaymentMethodObserver
{
    public function saved(PaymentMethod $method): void
    {
        app(PaymentMethodCatalog::class)->flush();
    }

    public function deleted(PaymentMethod $method): void
    {
        app(PaymentMethodCatalog::class)->flush();
    }
}
