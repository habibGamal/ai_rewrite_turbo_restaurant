<?php

namespace App\Filament\Navigation;

use App\Filament\Pages\AiAssistant\AiConnections;
use App\Filament\Pages\AiAssistant\AiToolCallLog;
use App\Filament\Pages\AllProducts;
use App\Filament\Pages\CloudBackupPage;
use App\Filament\Pages\CompaniesAccounts;
use App\Filament\Pages\ExcelImport;
use App\Filament\Pages\HistoryImport;
use App\Filament\Pages\PlatformConnectionPage;
use App\Filament\Pages\Reports\CashierCommissionReport;
use App\Filament\Pages\Reports\ChannelPerformanceReport;
use App\Filament\Pages\Reports\CostHistoryReport;
use App\Filament\Pages\Reports\CurrentShiftReport;
use App\Filament\Pages\Reports\CustomersPerformanceReport;
use App\Filament\Pages\Reports\CustomFeesReport;
use App\Filament\Pages\Reports\DailyComparisonReport;
use App\Filament\Pages\Reports\EquipmentReport;
use App\Filament\Pages\Reports\ExpensesReport;
use App\Filament\Pages\Reports\InventoryMovementsReport;
use App\Filament\Pages\Reports\ItemLedgerReport;
use App\Filament\Pages\Reports\PeakHoursPerformanceReport;
use App\Filament\Pages\Reports\PeriodShiftReport;
use App\Filament\Pages\Reports\ProductsSalesPerformanceReport;
use App\Filament\Pages\Reports\ReturnsReport;
use App\Filament\Pages\Reports\ShiftLogsReport;
use App\Filament\Pages\Reports\StockReport;
use App\Filament\Pages\Reports\TaxReport;
use App\Filament\Pages\ReportsHub;
use App\Filament\Pages\Settings;
use App\Filament\Pages\SetupWizard;
use App\Filament\Pages\ShiftMoney\ShiftMoneyPage;
use App\Filament\Pages\ShiftTransferTools;
use App\Filament\Pages\TaxRules;
use App\Filament\Pages\VendorConsole;
use App\Filament\Resources\AuditLogs\AuditLogResource;
use App\Filament\Resources\CaptainDevices\CaptainDeviceResource;
use App\Filament\Resources\Categories\CategoryResource;
use App\Filament\Resources\ConsumableProducts\ConsumableProductResource;
use App\Filament\Resources\Customers\CustomerResource;
use App\Filament\Resources\Equipment\EquipmentResource;
use App\Filament\Resources\Expenses\ExpenseResource;
use App\Filament\Resources\ExpenseTypes\ExpenseTypeResource;
use App\Filament\Resources\InventoryItems\InventoryItemResource;
use App\Filament\Resources\LabelTemplates\LabelTemplateResource;
use App\Filament\Resources\OrderReturns\OrderReturnResource;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\OrderTypeRows\OrderTypeRowResource;
use App\Filament\Resources\PaymentMethods\PaymentMethodResource;
use App\Filament\Resources\Printers\PrinterResource;
use App\Filament\Resources\ProductGroups\ProductGroupResource;
use App\Filament\Resources\PurchaseInvoices\PurchaseInvoiceResource;
use App\Filament\Resources\ReturnPurchaseInvoices\ReturnPurchaseInvoiceResource;
use App\Filament\Resources\RevenueTypes\RevenueTypeResource;
use App\Filament\Resources\Roles\RoleResource;
use App\Filament\Resources\StockIssues\StockIssueResource;
use App\Filament\Resources\Stocktakings\StocktakingResource;
use App\Filament\Resources\StockTransfers\StockTransferResource;
use App\Filament\Resources\Suppliers\SupplierResource;
use App\Filament\Resources\Terminals\TerminalResource;
use App\Filament\Resources\Users\UserResource;
use App\Filament\Resources\Warehouses\WarehouseResource;
use App\Filament\Resources\Wastes\WasteResource;
use App\Modules\Wording;
use App\Services\FeatureService;
use Closure;
use Filament\Resources\Resource;

/**
 * The sidebar of the new admin UI, in one place: which group, label and
 * position every existing screen gets, and which are hidden.
 *
 * It only regroups, renames and hides the items the panel already offers (see
 * AdminNavigationBuilder). It never adds a link, so a user never sees a screen
 * in the new UI they could not open in the old one. Screens missing from the
 * map keep their old group, label and sort; a test makes sure none is.
 *
 * «الرئيسية» (HomePage) is not mapped: it has no group and is always first.
 * The report pages are mapped as hidden; the «التقارير» group holds only the hub.
 * Likewise the three per-type product screens are hidden: «كل المنتجات» (AllProducts)
 * is the one product link.
 *
 * Pins and «طي الكل» key on the screen class and the group label, so they keep
 * working in both UIs.
 */
final class NewAdminNavigation
{
    public const GROUP_SALES = 'المبيعات';

    public const GROUP_PRODUCTS = 'المنتجات';

    public const GROUP_PURCHASES = 'المشتريات';

    public const GROUP_INVENTORY = 'المخزون والتصنيع';

    public const GROUP_MONEY = 'المال';

    public const GROUP_REPORTS = 'التقارير';

    public const GROUP_OPERATIONS = 'إعدادات التشغيل';

    public const GROUP_SYSTEM = 'النظام';

    public const GROUP_SUPPORT = 'الدعم الفني';

    /**
     * Groups in sidebar order, each with its icon. Only the first is open by
     * default.
     *
     * @return list<array{label: string, icon: string, open: bool}>
     */
    public static function groups(): array
    {
        return [
            ['label' => self::GROUP_SALES, 'icon' => 'heroicon-o-shopping-cart', 'open' => true],
            ['label' => self::GROUP_PRODUCTS, 'icon' => 'heroicon-o-cube', 'open' => false],
            ['label' => self::GROUP_PURCHASES, 'icon' => 'heroicon-o-truck', 'open' => false],
            ['label' => self::GROUP_INVENTORY, 'icon' => 'heroicon-o-archive-box', 'open' => false],
            ['label' => self::GROUP_MONEY, 'icon' => 'heroicon-o-banknotes', 'open' => false],
            ['label' => self::GROUP_REPORTS, 'icon' => 'heroicon-o-chart-bar', 'open' => false],
            ['label' => self::GROUP_OPERATIONS, 'icon' => 'heroicon-o-adjustments-horizontal', 'open' => false],
            ['label' => self::GROUP_SYSTEM, 'icon' => 'heroicon-o-cog-6-tooth', 'open' => false],
            ['label' => self::GROUP_SUPPORT, 'icon' => 'heroicon-o-key', 'open' => false],
        ];
    }

    /**
     * Labels of the groups that start collapsed (every group but the first).
     *
     * @return list<string>
     */
    public static function collapsedByDefault(): array
    {
        return array_values(array_map(
            fn (array $group): string => $group['label'],
            array_filter(self::groups(), fn (array $group): bool => ! $group['open']),
        ));
    }

    /**
     * Groups only the vendor account may see, even if a screen in them were
     * ever opened to someone else.
     *
     * @return list<string>
     */
    public static function vendorOnlyGroups(): array
    {
        return [self::GROUP_SUPPORT];
    }

    /**
     * Where a screen goes in the new UI, or null when it is not mapped.
     * `label` null keeps the screen's own label; `sort` is its position in
     * the group; `hidden` removes it from the new sidebar.
     *
     * @param  class-string  $class
     * @return array{group: string, label: ?string, sort: int, hidden: bool}|null
     */
    public static function entry(string $class): ?array
    {
        $entry = self::map()[$class] ?? null;

        if ($entry === null) {
            return null;
        }

        $label = $entry['label'] ?? null;

        return [
            'group' => $entry['group'],
            'label' => $label instanceof Closure ? $label() : ($label === null ? null : Wording::text($label)),
            'sort' => $entry['sort'],
            'hidden' => $entry['hidden'] ?? false,
        ];
    }

    /**
     * Filament's navigation key for a mapped class ("page:..." or
     * "resource:..."), the same key the pinnable sidebar puts on each item.
     *
     * @return array<string, class-string>
     */
    public static function keyedClasses(): array
    {
        $keyed = [];

        foreach (array_keys(self::map()) as $class) {
            $prefix = is_subclass_of($class, Resource::class) ? 'resource:' : 'page:';
            $keyed[$prefix.str_replace('\\', '', ltrim($class, '\\'))] = $class;
        }

        return $keyed;
    }

    /**
     * Screens that live in a module are named by string: core code never imports
     * module classes (tests/Feature/ArchTest.php). NewAdminNavigationTest checks
     * that every name is a real class.
     *
     * @return array<class-string, array{group: string, label?: string|Closure|null, sort: int, hidden?: bool}>
     */
    public static function map(): array
    {
        $sales = self::GROUP_SALES;
        $products = self::GROUP_PRODUCTS;
        $purchases = self::GROUP_PURCHASES;
        $inventory = self::GROUP_INVENTORY;
        $money = self::GROUP_MONEY;
        $reports = self::GROUP_REPORTS;
        $operations = self::GROUP_OPERATIONS;
        $system = self::GROUP_SYSTEM;
        $support = self::GROUP_SUPPORT;

        $map = [
            // المبيعات
            OrderResource::class => ['group' => $sales, 'label' => 'الطلبات', 'sort' => 1],
            OrderReturnResource::class => ['group' => $sales, 'label' => 'المرتجعات', 'sort' => 2],
            CustomerResource::class => ['group' => $sales, 'label' => 'العملاء', 'sort' => 3],
            CompaniesAccounts::class => ['group' => $sales, 'label' => 'حسابات الشركات', 'sort' => 4],
            'App\\Modules\\ExternalSellers\\Filament\\Resources\\ExternalSellers\\ExternalSellerResource' => ['group' => $sales, 'label' => 'البائعون الخارجيون', 'sort' => 5],
            'App\\Modules\\ExternalSellers\\Filament\\Pages\\ExternalSellerAccounts' => ['group' => $sales, 'label' => 'مستحقات البائعين الخارجيين', 'sort' => 6],

            // المنتجات: «كل المنتجات» replaces the three per-type links (their pages and routes stay)
            AllProducts::class => ['group' => $products, 'label' => 'كل المنتجات', 'sort' => 0],
            'App\\Modules\\Manufacturing\\Filament\\Resources\\ManufacturedProducts\\ManufacturedProductResource' => ['group' => $products, 'label' => 'المنتجات المصنعة', 'sort' => 1, 'hidden' => true],
            'App\\Modules\\Manufacturing\\Filament\\Resources\\RawMaterialProducts\\RawMaterialProductResource' => ['group' => $products, 'label' => 'المواد الخام', 'sort' => 2, 'hidden' => true],
            ConsumableProductResource::class => ['group' => $products, 'label' => 'المنتجات الاستهلاكية', 'sort' => 3, 'hidden' => true],
            ProductGroupResource::class => ['group' => $products, 'label' => 'الموديلات', 'sort' => 4],
            CategoryResource::class => ['group' => $products, 'label' => 'الفئات', 'sort' => 5],
            LabelTemplateResource::class => ['group' => $products, 'label' => 'تصميمات الملصقات', 'sort' => 6],

            // المشتريات
            PurchaseInvoiceResource::class => ['group' => $purchases, 'label' => 'فواتير الشراء', 'sort' => 1],
            ReturnPurchaseInvoiceResource::class => ['group' => $purchases, 'label' => 'مرتجعات الشراء', 'sort' => 2],
            SupplierResource::class => ['group' => $purchases, 'label' => 'الموردون', 'sort' => 3],

            // المخزون والتصنيع
            InventoryItemResource::class => ['group' => $inventory, 'label' => 'أرصدة المخزون', 'sort' => 1],
            StockIssueResource::class => ['group' => $inventory, 'label' => 'أذون الصرف', 'sort' => 2],
            StockTransferResource::class => ['group' => $inventory, 'label' => 'أذون التحويل', 'sort' => 3],
            StocktakingResource::class => ['group' => $inventory, 'label' => 'الجرد', 'sort' => 4],
            WasteResource::class => ['group' => $inventory, 'label' => 'التالف', 'sort' => 5],
            'App\\Modules\\Manufacturing\\Filament\\Resources\\ManufacturingOrders\\ManufacturingOrderResource' => ['group' => $inventory, 'label' => 'أوامر التصنيع', 'sort' => 6],
            'App\\Modules\\Manufacturing\\Filament\\Resources\\ManufacturingRecipes\\ManufacturingRecipeResource' => ['group' => $inventory, 'label' => 'وصفات التصنيع', 'sort' => 7],
            WarehouseResource::class => ['group' => $inventory, 'label' => 'المخازن', 'sort' => 8],

            // المال (the shift money page keeps its own label: it changes with the revenues feature)
            ShiftMoneyPage::class => ['group' => $money, 'label' => null, 'sort' => 1],
            ExpenseResource::class => ['group' => $money, 'label' => 'المصروفات', 'sort' => 2],
            ExpenseTypeResource::class => ['group' => $money, 'label' => 'أنواع المصروفات', 'sort' => 3],
            RevenueTypeResource::class => ['group' => $money, 'label' => 'بنود الإيرادات', 'sort' => 4],

            // التقارير: one hub link; the reports keep their names for the hub's cards and are hidden here
            ReportsHub::class => ['group' => $reports, 'label' => 'كل التقارير', 'sort' => 0],
            CurrentShiftReport::class => ['group' => $reports, 'label' => 'اليوم', 'sort' => 1],
            PeriodShiftReport::class => ['group' => $reports, 'label' => 'فترة الورديات', 'sort' => 2],
            DailyComparisonReport::class => ['group' => $reports, 'label' => 'مقارنة الأيام والفترات', 'sort' => 3],
            ShiftLogsReport::class => ['group' => $reports, 'label' => 'سجل أنشطة الوردية', 'sort' => 4],
            ExpensesReport::class => ['group' => $reports, 'label' => fn (): string => Wording::text(app(FeatureService::class)->revenuesEnabled() ? 'المصروفات والإيرادات' : 'المصروفات'), 'sort' => 5],
            ReturnsReport::class => ['group' => $reports, 'label' => 'المرتجعات', 'sort' => 6],
            CustomFeesReport::class => ['group' => $reports, 'label' => 'الرسوم الإضافية', 'sort' => 7],
            ProductsSalesPerformanceReport::class => ['group' => $reports, 'label' => 'أداء المنتجات', 'sort' => 8],
            ChannelPerformanceReport::class => ['group' => $reports, 'label' => 'أداء القنوات', 'sort' => 9],
            'App\\Modules\\WebOrders\\Filament\\Pages\\Reports\\WebOrdersReport' => ['group' => $reports, 'label' => 'طلبات الويب', 'sort' => 10],
            PeakHoursPerformanceReport::class => ['group' => $reports, 'label' => 'أداء ساعات الذروة', 'sort' => 11],
            CustomersPerformanceReport::class => ['group' => $reports, 'label' => 'أداء العملاء', 'sort' => 12],
            CashierCommissionReport::class => ['group' => $reports, 'label' => 'عمولات الكاشير', 'sort' => 13],
            'App\\Modules\\Delivery\\Filament\\Pages\\Reports\\DriverPerformanceReport' => ['group' => $reports, 'label' => 'أداء السائقين', 'sort' => 14],
            'App\\Modules\\Restaurant\\Filament\\Pages\\Reports\\KitchenPerformanceReport' => ['group' => $reports, 'label' => 'أداء المطبخ', 'sort' => 15],
            StockReport::class => ['group' => $reports, 'label' => 'المخزون', 'sort' => 16],
            InventoryMovementsReport::class => ['group' => $reports, 'label' => 'حركة المخزون', 'sort' => 17],
            ItemLedgerReport::class => ['group' => $reports, 'label' => 'كشف حركة صنف', 'sort' => 18],
            'App\\Modules\\Manufacturing\\Filament\\Pages\\Reports\\ManufacturingYieldReport' => ['group' => $reports, 'label' => 'التصنيع والهالك الإنتاجي', 'sort' => 19],
            CostHistoryReport::class => ['group' => $reports, 'label' => 'سجل تغيير التكلفة', 'sort' => 20],
            EquipmentReport::class => ['group' => $reports, 'label' => 'المعدات', 'sort' => 21],
            TaxReport::class => ['group' => $reports, 'label' => 'الضرائب', 'sort' => 22],

            // إعدادات التشغيل
            OrderTypeRowResource::class => ['group' => $operations, 'label' => 'أنواع الطلبات', 'sort' => 1],
            PaymentMethodResource::class => ['group' => $operations, 'label' => 'طرق الدفع', 'sort' => 2],
            PrinterResource::class => ['group' => $operations, 'label' => 'الطابعات', 'sort' => 3],
            TerminalResource::class => ['group' => $operations, 'label' => 'منافذ البيع', 'sort' => 4],
            CaptainDeviceResource::class => ['group' => $operations, 'label' => 'أجهزة الكابتن', 'sort' => 5],
            'App\\Modules\\Restaurant\\Filament\\Resources\\KitchenStations\\KitchenStationResource' => ['group' => $operations, 'label' => 'محطات المطبخ', 'sort' => 6],
            'App\\Modules\\Restaurant\\Filament\\Resources\\TableTypes\\TableTypeResource' => ['group' => $operations, 'label' => 'أنواع الطاولات', 'sort' => 7],
            'App\\Modules\\Delivery\\Filament\\Resources\\Drivers\\DriverResource' => ['group' => $operations, 'label' => 'السائقون', 'sort' => 8],
            'App\\Modules\\Delivery\\Filament\\Resources\\Regions\\RegionResource' => ['group' => $operations, 'label' => 'المناطق', 'sort' => 9],
            EquipmentResource::class => ['group' => $operations, 'label' => 'المعدات', 'sort' => 10],
            TaxRules::class => ['group' => $operations, 'label' => 'قواعد الضرائب', 'sort' => 11],

            // النظام
            UserResource::class => ['group' => $system, 'label' => 'المستخدمون', 'sort' => 1],
            RoleResource::class => ['group' => $system, 'label' => 'الأدوار والصلاحيات', 'sort' => 2],
            Settings::class => ['group' => $system, 'label' => 'الإعدادات', 'sort' => 3],
            PlatformConnectionPage::class => ['group' => $system, 'label' => 'ربط المنصة', 'sort' => 4],
            AiConnections::class => ['group' => $system, 'label' => 'المساعد الذكي', 'sort' => 5],
            AiToolCallLog::class => ['group' => $system, 'label' => 'سجل المساعد الذكي', 'sort' => 6],
            AuditLogResource::class => ['group' => $system, 'label' => 'سجل التعديلات', 'sort' => 7],
            ExcelImport::class => ['group' => $system, 'label' => 'رفع ملف Excel / JSON', 'sort' => 8],

            // الدعم الفني (vendor only)
            VendorConsole::class => ['group' => $support, 'label' => 'لوحة الدعم الفني', 'sort' => 1],
            SetupWizard::class => ['group' => $support, 'label' => 'معالج الإعداد', 'sort' => 2],
            HistoryImport::class => ['group' => $support, 'label' => 'استيراد سجل الطلبات القديم', 'sort' => 3],
            ShiftTransferTools::class => ['group' => $support, 'label' => 'تقسيم الورديات ونقل الطلبات', 'sort' => 4],
            CloudBackupPage::class => ['group' => $support, 'label' => 'النسخ الاحتياطي السحابي', 'sort' => 5],
        ];

        // The reports are reached from the hub (ReportCatalog); their pages and routes stay.
        foreach ($map as $class => $entry) {
            if ($entry['group'] === $reports && $class !== ReportsHub::class) {
                $map[$class]['hidden'] = true;
            }
        }

        return $map;
    }
}
