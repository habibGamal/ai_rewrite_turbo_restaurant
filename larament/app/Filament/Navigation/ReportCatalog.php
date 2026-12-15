<?php

namespace App\Filament\Navigation;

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
use App\Modules\ModuleScreens;
use Filament\Pages\Page;

/**
 * The reports shown on the «التقارير» hub of the new admin UI, grouped in four
 * topics, each with a one-line description.
 *
 * It only lists reports the user could already open in the old UI (the page's
 * own canAccess plus module and feature gating), so the hub never reveals a
 * report. Reports owned by a module are named by string: core code never
 * imports module classes (tests/Feature/ArchTest.php); a test checks every
 * name is a real page.
 */
final class ReportCatalog
{
    public const TOPIC_SALES = 'المبيعات';

    public const TOPIC_MONEY = 'المال';

    public const TOPIC_INVENTORY = 'المخزون';

    public const TOPIC_TEAM = 'الفريق';

    /**
     * Topics and their reports, in display order. The report's name comes
     * from NewAdminNavigation (one place for names).
     *
     * @return array<string, array<class-string, string>> topic => [report class => description]
     */
    public static function topics(): array
    {
        return [
            self::TOPIC_SALES => [
                CurrentShiftReport::class => 'مبيعات الوردية المفتوحة وحالة الطلبات والإيراد لحظة بلحظة.',
                PeriodShiftReport::class => 'ملخص المبيعات والأرباح عن فترة أو عدة ورديات.',
                DailyComparisonReport::class => 'مقارنة المبيعات بين يومين أو فترتين.',
                ProductsSalesPerformanceReport::class => 'الأصناف الأكثر والأقل مبيعاً وأرباحها.',
                ChannelPerformanceReport::class => 'أداء كل قناة بيع وطريقة طلب.',
                'App\\Modules\\WebOrders\\Filament\\Pages\\Reports\\WebOrdersReport' => 'الطلبات الواردة من الموقع وحالتها.',
                PeakHoursPerformanceReport::class => 'الساعات والأيام الأكثر ازدحاماً.',
                CustomersPerformanceReport::class => 'أكثر العملاء شراءً وتكرار زياراتهم.',
                ReturnsReport::class => 'المرتجعات وقيمتها وأسبابها.',
            ],
            self::TOPIC_MONEY => [
                ExpensesReport::class => 'المصروفات وبنودها عن فترة محددة.',
                CustomFeesReport::class => 'الرسوم الإضافية المحصلة على الطلبات.',
                TaxReport::class => 'الضرائب المحتسبة على المبيعات.',
                CostHistoryReport::class => 'تغيّر تكلفة الأصناف عبر الزمن.',
            ],
            self::TOPIC_INVENTORY => [
                StockReport::class => 'الأرصدة الحالية وقيمة المخزون.',
                InventoryMovementsReport::class => 'الوارد والصادر من المخزن عن فترة.',
                ItemLedgerReport::class => 'كل حركات صنف واحد وأرصدته.',
                'App\\Modules\\Manufacturing\\Filament\\Pages\\Reports\\ManufacturingYieldReport' => 'كميات التصنيع والهالك الإنتاجي.',
                EquipmentReport::class => 'المعدات وحالتها وتكاليفها.',
            ],
            self::TOPIC_TEAM => [
                CashierCommissionReport::class => 'عمولات الكاشير عن فترة محددة.',
                ShiftLogsReport::class => 'ما جرى في الوردية من تعديلات وأحداث.',
                'App\\Modules\\Delivery\\Filament\\Pages\\Reports\\DriverPerformanceReport' => 'عدد التوصيلات وزمنها لكل سائق.',
                'App\\Modules\\Restaurant\\Filament\\Pages\\Reports\\KitchenPerformanceReport' => 'زمن التحضير وأداء محطات المطبخ.',
            ],
        ];
    }

    /**
     * Whether the signed-in user can open the report right now.
     *
     * @param  class-string  $class
     */
    public static function canOpen(string $class): bool
    {
        return class_exists($class)
            && is_subclass_of($class, Page::class)
            && ModuleScreens::allows($class)
            && $class::canAccess();
    }

    /**
     * The cards the signed-in user may see, by topic. Topics without a card
     * are left out.
     *
     * @return list<array{topic: string, cards: list<array{class: class-string, label: string, description: string, url: string}>}>
     */
    public static function forUser(): array
    {
        $result = [];

        foreach (self::topics() as $topic => $reports) {
            $cards = [];

            foreach ($reports as $class => $description) {
                if (! self::canOpen($class)) {
                    continue;
                }

                $cards[] = [
                    'class' => $class,
                    'label' => NewAdminNavigation::entry($class)['label'] ?? $class::getNavigationLabel(),
                    'description' => $description,
                    'url' => $class::getUrl(),
                ];
            }

            if ($cards !== []) {
                $result[] = ['topic' => $topic, 'cards' => $cards];
            }
        }

        return $result;
    }

    public static function hasAny(): bool
    {
        foreach (self::topics() as $reports) {
            foreach (array_keys($reports) as $class) {
                if (self::canOpen($class)) {
                    return true;
                }
            }
        }

        return false;
    }
}
