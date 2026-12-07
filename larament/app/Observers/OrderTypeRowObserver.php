<?php

namespace App\Observers;

use App\Models\OrderTypeRow;
use App\Orders\DiscountTypePermissions;
use App\Orders\TabPermissions;

class OrderTypeRowObserver
{
    public function __construct(
        private readonly TabPermissions $tabPermissions,
        private readonly DiscountTypePermissions $discountPermissions,
    ) {}

    public function created(OrderTypeRow $row): void
    {
        $this->tabPermissions->ensureForType($row);
        $this->discountPermissions->ensureForType($row);
    }

    public function updated(OrderTypeRow $row): void
    {
        if ($row->wasChanged('code')) {
            $oldCode = (string) $row->getOriginal('code');
            $this->tabPermissions->renameForType($oldCode, $row);
            $this->discountPermissions->renameForType($oldCode, $row);
        }
    }

    public function deleted(OrderTypeRow $row): void
    {
        $this->tabPermissions->removeForType($row);
        $this->discountPermissions->removeForType($row);
    }
}
