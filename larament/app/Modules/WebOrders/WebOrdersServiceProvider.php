<?php

namespace App\Modules\WebOrders;

use App\Core\Contracts\WebsiteLink;
use App\Core\Events\OrderItemsChanged;
use App\Core\Events\OrderReturned;
use App\Models\Order;
use App\Models\Product;
use App\Modules\Module;
use App\Modules\ModuleServiceProvider;
use App\Modules\WebOrders\Behaviors\WebDeliveryBehavior;
use App\Modules\WebOrders\Behaviors\WebTakeawayBehavior;
use App\Modules\WebOrders\Console\SendWebsiteSyncCommand;
use App\Modules\WebOrders\Listeners\PushCatalogToWebsite;
use App\Modules\WebOrders\Listeners\SendOrderEditToWebsite;
use App\Modules\WebOrders\Listeners\SendReturnToWebsite;
use App\Modules\WebOrders\Services\WebsiteConnectionTester;
use App\Modules\WebOrders\Services\WebsiteSyncQueue;
use App\Orders\OrderBehaviorRegistry;
use Filament\Support\Facades\FilamentView;
use Filament\View\PanelsRenderHook;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\HtmlString;

/**
 * Web orders module: orders placed on the linked website, accepted and
 * handled from the cashier screen.
 *
 * Its admin screens under Filament/ are registered by ModuleFilament and
 * hidden by ModuleScreens while the module is off.
 */
class WebOrdersServiceProvider extends ModuleServiceProvider
{
    public function module(): Module
    {
        return Module::WEB_ORDERS;
    }

    public function register(): void
    {
        // Registered whether the module is on or off: existing web order
        // types must keep resolving. Neither behaviour is offered for a new
        // order type; the website creates its own rows.
        $this->app->extend(OrderBehaviorRegistry::class, function (OrderBehaviorRegistry $registry): OrderBehaviorRegistry {
            $registry->register('web_delivery', WebDeliveryBehavior::class, 'اونلاين دليفري', selectable: false, module: Module::WEB_ORDERS, sort: 50);
            $registry->register('web_takeaway', WebTakeawayBehavior::class, 'اونلاين تيك أواي', selectable: false, module: Module::WEB_ORDERS, sort: 60);

            return $registry;
        });

        // Core settings test and resume the website link through this contract (ADR 0002).
        $this->app->bind(WebsiteLink::class, WebsiteConnectionTester::class);

        // One instance per request so an edit that fires two events is queued once.
        $this->app->scoped(SendOrderEditToWebsite::class);
    }

    /**
     * Routes and the web-orders channel are always registered (route:cache
     * holds them whatever the switch says); the cashier routes answer 404
     * while the module is off. Queued website updates keep going out too.
     */
    protected function bootAlways(): void
    {
        $this->loadRoutesFrom(__DIR__.'/routes.php');

        Broadcast::channel('web-orders', function ($user) {
            return $user !== null;
        });

        if ($this->app->runningInConsole()) {
            $this->commands([SendWebsiteSyncCommand::class]);
        }

        // POS → website changes after accept and catalog changes, through the sync queue
        // (ADR 0001–0003). Each listener checks the module switch when it runs.
        Event::listen(OrderReturned::class, SendReturnToWebsite::class);
        Event::listen(OrderItemsChanged::class, [SendOrderEditToWebsite::class, 'handleItemsChanged']);
        Order::saved(fn (Order $order) => app(SendOrderEditToWebsite::class)->handleOrderSaved($order));
        Product::saved(fn (Product $product) => app(PushCatalogToWebsite::class)->handle($product));
    }

    protected function bootModule(): void
    {
        // Red banner on every admin page while the website sync is paused (ADR 0002).
        FilamentView::registerRenderHook(
            PanelsRenderHook::PAGE_START,
            fn (): HtmlString => $this->pausedBanner(),
        );
    }

    private function pausedBanner(): HtmlString
    {
        $reason = app(WebsiteSyncQueue::class)->pausedReason();
        if ($reason === null) {
            return new HtmlString('');
        }

        return new HtmlString(
            '<div role="alert" data-testid="website-sync-paused" style="background:#fee2e2;color:#991b1b;border:1px solid #fca5a5;border-radius:.5rem;padding:.75rem 1rem;margin-bottom:1rem;font-weight:600">'
            .e(WebsiteSyncQueue::PAUSED_MESSAGE).' — '.e($reason)
            .'</div>'
        );
    }
}
