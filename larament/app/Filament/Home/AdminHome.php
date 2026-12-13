<?php

namespace App\Filament\Home;

use App\Filament\Navigation\ReportCatalog;
use App\Filament\Pages\Reports\CurrentShiftReport;
use App\Filament\Pages\ReportsHub;
use App\Filament\Pages\ShiftMoney\ShiftMoneyPage;
use App\Filament\Resources\ConsumableProducts\ConsumableProductResource;
use App\Filament\Resources\Customers\CustomerResource;
use App\Filament\Resources\InventoryItems\InventoryItemResource;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\PurchaseInvoices\PurchaseInvoiceResource;
use App\Filament\Resources\Stocktakings\StocktakingResource;
use App\Models\InventoryItem;
use App\Models\Shift;
use App\Modules\ModuleScreens;
use App\Services\ShiftsReportService;
use App\Support\ReportVisibility;
use Filament\Pages\Page;
use Filament\Resources\Resource;
use Illuminate\Support\Facades\DB;

/**
 * What the new admin UI's home page shows: the current shift, today's key
 * numbers, alerts and shortcut tiles. Every part follows the rules of the
 * screen it points to (policy or page access, module and feature gating, and
 * `view_profit` for profit), so the home page never shows a user something
 * the rest of the panel would hide from them.
 */
final class AdminHome
{
    /**
     * Where a failed website update is looked at: the web orders report. Named
     * by string, core code never imports module classes (ArchTest).
     */
    private const WEB_ORDERS_REPORT = 'App\\Modules\\WebOrders\\Filament\\Pages\\Reports\\WebOrdersReport';

    /** Product screens "add a product" can open, first one the user may use. */
    private const PRODUCT_RESOURCES = [
        ConsumableProductResource::class,
        'App\\Modules\\Manufacturing\\Filament\\Resources\\ManufacturedProducts\\ManufacturedProductResource',
        'App\\Modules\\Manufacturing\\Filament\\Resources\\RawMaterialProducts\\RawMaterialProductResource',
    ];

    /**
     * Current shift and today's numbers. Null `numbers` when the user cannot
     * open the day report; `profit` is null without `view_profit`.
     *
     * @return array{open: bool, started_at: ?string, cashier: ?string, numbers: ?array{sales: float, completed: int, processing: int, expenses: float, average: float, profit: ?float}}
     */
    public static function shift(): array
    {
        $service = app(ShiftsReportService::class);
        $shift = $service->getCurrentShift();

        if (! $shift instanceof Shift) {
            return ['open' => false, 'started_at' => null, 'cashier' => null, 'numbers' => null];
        }

        $numbers = null;

        if (self::canOpenPage(CurrentShiftReport::class)) {
            $stats = $service->calculateShiftStats($shift);
            $orders = $service->calculateOrderStats($shift);

            $numbers = [
                'sales' => (float) $stats['sales'],
                'completed' => (int) $orders['completed']['count'],
                'processing' => (int) $orders['processing']['count'],
                'expenses' => (float) $stats['expenses'],
                'average' => (float) $stats['avgReceiptValue'],
                'profit' => ReportVisibility::canViewProfit() ? (float) $stats['profit'] : null,
            ];
        }

        return [
            'open' => true,
            'started_at' => $shift->start_at?->format('d/m/Y H:i'),
            'cashier' => $shift->user?->name,
            'numbers' => $numbers,
        ];
    }

    /**
     * Things that need a look. Each alert is a message with an optional link,
     * and appears only if the user can act on it.
     *
     * @return list<array{key: string, color: string, message: string, url: ?string, action: ?string}>
     */
    public static function alerts(bool $shiftOpen): array
    {
        $alerts = [];

        if (! $shiftOpen) {
            $alerts[] = [
                'key' => 'no-shift',
                'color' => 'warning',
                'message' => 'لا توجد وردية مفتوحة الآن. افتح وردية من شاشة الكاشير لبدء البيع.',
                'url' => null,
                'action' => null,
            ];
        }

        if (self::canOpenResource(InventoryItemResource::class)) {
            $low = self::lowStockCount();

            if ($low > 0) {
                $alerts[] = [
                    'key' => 'low-stock',
                    'color' => 'danger',
                    'message' => "يوجد {$low} صنف وصل رصيده إلى الحد الأدنى أو أقل.",
                    'url' => InventoryItemResource::getUrl('index', ['tableFilters' => ['low_stock' => ['isActive' => true]]]),
                    'action' => 'عرض الأصناف',
                ];
            }
        }

        $webOrders = self::WEB_ORDERS_REPORT;

        if (self::canOpenPage($webOrders)) {
            $failed = self::failedWebsiteSyncCount();

            if ($failed > 0) {
                $alerts[] = [
                    'key' => 'website-sync',
                    'color' => 'danger',
                    'message' => "تعذّر إرسال {$failed} تحديث إلى الموقع، وستُعاد المحاولة تلقائياً.",
                    'url' => $webOrders::getUrl(),
                    'action' => 'عرض طلبات الويب',
                ];
            }
        }

        return $alerts;
    }

    /**
     * Shortcut tiles the user can open, at most eight.
     *
     * @return list<array{key: string, label: string, icon: string, url: string}>
     */
    public static function tiles(): array
    {
        $candidates = [
            ['key' => 'today', 'label' => 'تقرير اليوم', 'icon' => 'heroicon-o-chart-bar', 'url' => self::pageUrl(CurrentShiftReport::class)],
            ['key' => 'orders', 'label' => 'الطلبات', 'icon' => 'heroicon-o-shopping-cart', 'url' => self::resourceUrl(OrderResource::class)],
            ['key' => 'add-product', 'label' => 'إضافة منتج', 'icon' => 'heroicon-o-plus-circle', 'url' => self::newProductUrl()],
            ['key' => 'new-purchase', 'label' => 'فاتورة شراء جديدة', 'icon' => 'heroicon-o-truck', 'url' => self::resourceUrl(PurchaseInvoiceResource::class, 'create')],
            ['key' => 'stocktaking', 'label' => 'الجرد', 'icon' => 'heroicon-o-clipboard-document-check', 'url' => self::resourceUrl(StocktakingResource::class)],
            ['key' => 'shift-money', 'label' => 'مصروفات الورديات', 'icon' => 'heroicon-o-banknotes', 'url' => self::pageUrl(ShiftMoneyPage::class)],
            ['key' => 'customers', 'label' => 'العملاء', 'icon' => 'heroicon-o-users', 'url' => self::resourceUrl(CustomerResource::class)],
            ['key' => 'reports', 'label' => 'كل التقارير', 'icon' => 'heroicon-o-document-chart-bar', 'url' => ReportCatalog::hasAny() ? ReportsHub::getUrl() : null],
        ];

        return array_values(array_filter($candidates, fn (array $tile): bool => $tile['url'] !== null));
    }

    public static function lowStockCount(): int
    {
        return InventoryItem::query()
            ->whereRaw('quantity <= (SELECT min_stock FROM products WHERE products.id = inventory_items.product_id)')
            ->count();
    }

    /**
     * Updates the website did not accept (module web orders). 0 while the
     * module is off, the table is missing or the user cannot see web orders.
     */
    public static function failedWebsiteSyncCount(): int
    {
        if (! ModuleScreens::allows(self::WEB_ORDERS_REPORT)) {
            return 0;
        }

        return (int) DB::table('website_sync_items')->where('state', 'failed')->count();
    }

    /**
     * @param  class-string  $class
     */
    private static function canOpenPage(string $class): bool
    {
        return class_exists($class)
            && is_subclass_of($class, Page::class)
            && ModuleScreens::allows($class)
            && $class::canAccess();
    }

    /**
     * @param  class-string<resource>  $class
     */
    private static function canOpenResource(string $class): bool
    {
        return class_exists($class) && ModuleScreens::allows($class) && $class::canAccess();
    }

    /**
     * @param  class-string  $class
     */
    private static function pageUrl(string $class): ?string
    {
        return self::canOpenPage($class) ? $class::getUrl() : null;
    }

    /**
     * @param  class-string<resource>  $class
     */
    private static function resourceUrl(string $class, string $page = 'index'): ?string
    {
        if (! self::canOpenResource($class) || ! $class::hasPage($page)) {
            return null;
        }

        if ($page === 'create' && ! $class::canCreate()) {
            return null;
        }

        return $class::getUrl($page);
    }

    private static function newProductUrl(): ?string
    {
        foreach (self::PRODUCT_RESOURCES as $class) {
            $url = self::resourceUrl($class, 'create');

            if ($url !== null) {
                return $url;
            }
        }

        return null;
    }
}
