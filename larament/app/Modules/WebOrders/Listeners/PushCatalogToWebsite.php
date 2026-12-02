<?php

namespace App\Modules\WebOrders\Listeners;

use App\Enums\SettingKey;
use App\Models\Product;
use App\Modules\Module;
use App\Modules\ModuleServiceProvider;
use App\Modules\WebOrders\Services\WebsiteSyncQueue;

/**
 * Catalog push (ADR 0003): when a product's price or on/off changes on the
 * products-source POS, the website updates every product linked to it.
 *
 * Products-source POS = node type "master" or "independent" (a branch, "slave",
 * takes its catalog from the master and never pushes). Nothing is queued while
 * the website link has no integration token, so a POS without a website never
 * fills the queue.
 */
class PushCatalogToWebsite
{
    public function __construct(private readonly WebsiteSyncQueue $queue) {}

    public function handle(Product $product): void
    {
        if (! $product->wasChanged(['price', 'is_active']) || ! self::isProductsSource()) {
            return;
        }

        $ref = trim((string) $product->product_ref);
        if ($ref === '') {
            return;
        }

        $this->queue->enqueueCatalog(
            $ref,
            $product->wasChanged('price') ? (float) $product->price : null,
            $product->wasChanged('is_active') ? (bool) $product->is_active : null,
        );
    }

    public static function isProductsSource(): bool
    {
        return ModuleServiceProvider::enabledNow(Module::WEB_ORDERS)
            && (string) setting(SettingKey::NODE_TYPE) !== 'slave'
            && trim((string) setting(SettingKey::WEBSITE_INTEGRATION_TOKEN)) !== ''
            && trim((string) setting(SettingKey::WEBSITE_URL)) !== '';
    }
}
