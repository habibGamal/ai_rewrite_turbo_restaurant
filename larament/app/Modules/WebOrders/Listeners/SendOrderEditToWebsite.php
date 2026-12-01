<?php

namespace App\Modules\WebOrders\Listeners;

use App\Core\Events\OrderItemsChanged;
use App\Enums\OrderStatus;
use App\Models\Order;
use App\Modules\Module;
use App\Modules\ModuleServiceProvider;
use App\Modules\WebOrders\Services\WebsiteSyncQueue;
use Illuminate\Support\Facades\DB;

/**
 * The cashier changed an accepted cash web order (items, discount): the website takes the
 * POS totals (ADR 0001). Card-paid web orders cannot be edited, so they never get here.
 *
 * Fires on OrderItemsChanged (item edits) and on a saved order whose sub total, discount or
 * total changed (discount). One edit = one update, even when both fire in the same request.
 */
class SendOrderEditToWebsite
{
    /** @var array<int, true> orders already queued in this request */
    private array $queued = [];

    public function __construct(private readonly WebsiteSyncQueue $queue) {}

    public function handleItemsChanged(OrderItemsChanged $event): void
    {
        // Empty differences = a web order was just accepted and its items became live.
        if ($event->differences === []) {
            return;
        }

        $this->queueFor($event->order);
    }

    public function handleOrderSaved(Order $order): void
    {
        if (! $order->wasChanged(['sub_total', 'discount', 'total'])) {
            return;
        }

        $this->queueFor($order);
    }

    private function queueFor(Order $order): void
    {
        if (! self::applies($order) || isset($this->queued[$order->id])) {
            return;
        }

        $this->queued[$order->id] = true;
        $orderId = $order->id;

        // Send the totals as they are once everything in this change is saved.
        DB::afterCommit(function () use ($orderId): void {
            unset($this->queued[$orderId]);
            $fresh = Order::query()->find($orderId);
            if ($fresh !== null && self::applies($fresh)) {
                $this->queue->enqueueUpdate($fresh);
            }
        });
    }

    private static function applies(Order $order): bool
    {
        return in_array((string) $order->type, ['web_delivery', 'web_takeaway'], true)
            && ModuleServiceProvider::enabledNow(Module::WEB_ORDERS)
            && in_array($order->status, [OrderStatus::PROCESSING, OrderStatus::OUT_FOR_DELIVERY], true)
            && ! $order->isPaidOnlineWebOrder();
    }
}
