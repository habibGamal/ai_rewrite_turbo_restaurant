<?php

namespace App\Policies;

use App\Models\PaymentMethod;
use App\Models\User;

class PaymentMethodPolicy extends BasePolicy
{
    protected string $resource = 'payment_methods';

    public function delete(User $user, mixed $model): bool
    {
        if ($model instanceof PaymentMethod && ! $model->canBeDeleted()) {
            return false;
        }

        return parent::delete($user, $model);
    }

    public function forceDelete(User $user, mixed $model): bool
    {
        if ($model instanceof PaymentMethod && ! $model->canBeDeleted()) {
            return false;
        }

        return parent::forceDelete($user, $model);
    }
}
