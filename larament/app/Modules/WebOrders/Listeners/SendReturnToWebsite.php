<?php

namespace App\Modules\WebOrders\Listeners;

use App\Core\Events\OrderReturned;
use App\Modules\Module;
use App\Modules\ModuleServiceProvider;
use App\Modules\WebOrders\Services\WebsiteSyncQueue;

/**
 * A return of a web order goes to the website through the sync queue (spec bug 4, ADR 0002):
 * a full return makes the website order «مرتجع», a partial one records the returned lines.
 */
class SendReturnToWebsite
{
    public function __construct(private readonly WebsiteSyncQueue $queue) {}

    public function handle(OrderReturned $event): void
    {
        if (! ModuleServiceProvider::enabledNow(Module::WEB_ORDERS)
            || ! in_array((string) $event->order->type, ['web_delivery', 'web_takeaway'], true)) {
            return;
        }

        $this->queue->enqueueReturn($event->order, $event->orderReturn);
    }
}
