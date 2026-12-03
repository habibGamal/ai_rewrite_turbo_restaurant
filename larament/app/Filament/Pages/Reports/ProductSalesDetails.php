<?php

namespace App\Filament\Pages\Reports;

use App\Filament\Components\ReportTerminalTabs;
use App\Models\Product;
use App\Services\Reports\ReportTerminalScope;
use App\Services\ShiftsReportService;
use App\Terminals\UserTerminalLock;
use Filament\Actions\Action;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;

/**
 * Sales, profit and trends of one product, opened from a row of the
 * products sales performance report with that report's period or shifts.
 */
class ProductSalesDetails extends Page implements HasForms
{
    use InteractsWithForms;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-chart-bar';

    protected static string|\UnitEnum|null $navigationGroup = 'التقارير';

    protected static ?string $navigationLabel = 'تفاصيل أداء المنتج';

    protected static ?string $title = 'تفاصيل أداء المنتج';

    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament.pages.reports.product-sales-details';

    public Product $product;

    public string $filterType = 'period';

    public ?string $startDate = null;

    public ?string $endDate = null;

    public ?string $presetPeriod = null;

    /** @var array<int|string> */
    public array $shifts = [];

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        return ProductsSalesPerformanceReport::canAccess();
    }

    public static function getRoutePath(Panel $panel): string
    {
        return '/reports/product-sales/{record}';
    }

    public static function getRelativeRouteName(Panel $panel): string
    {
        return 'reports.product-sales-details';
    }

    public function mount(int|string|Product $record): void
    {
        abort_unless(static::canAccess(), 403);

        $this->product = $record instanceof Product
            ? $record
            : Product::query()->with('category')->findOrFail((int) $record);

        $this->filterType = request()->query('filterType') === 'shifts' ? 'shifts' : 'period';
        $this->startDate = request()->query('startDate');
        $this->endDate = request()->query('endDate');
        $this->presetPeriod = request()->query('presetPeriod');

        $shiftsParam = request()->query('shifts', []);
        $this->shifts = array_values(array_filter(array_map('intval', is_array($shiftsParam) ? $shiftsParam : explode(',', (string) $shiftsParam))));

        if ($this->filterType === 'period') {
            $this->startDate ??= now()->subDays(29)->startOfDay()->toDateString();
            $this->endDate ??= now()->endOfDay()->toDateString();
        }

        $locked = UserTerminalLock::forUser();
        $terminal = request()->query(ReportTerminalScope::FILTER);
        $this->getForm('form')?->fill([
            ReportTerminalScope::FILTER => $locked !== null
                ? (string) $locked
                : (filled($terminal) ? (string) $terminal : ReportTerminalScope::ALL),
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                ReportTerminalTabs::make(fn (): array => $this->tabShiftIds()),
            ])
            ->statePath('data');
    }

    /** @return array<int|string> */
    private function tabShiftIds(): array
    {
        if ($this->filterType === 'shifts') {
            return $this->shifts;
        }

        return app(ShiftsReportService::class)
            ->shiftIdsQuery($this->startDate, $this->endDate, null)
            ->pluck('id')
            ->all();
    }

    /**
     * @return array{filterType: string, shiftIds: array<int|string>, startDate: ?string, endDate: ?string, terminal: string, tabShiftIds: array<int|string>}
     */
    public function getResolvedFilter(): array
    {
        $locked = UserTerminalLock::forUser();
        $terminal = $locked !== null
            ? (string) $locked
            : (string) ($this->data[ReportTerminalScope::FILTER] ?? ReportTerminalScope::ALL);

        return [
            'filterType' => $this->filterType,
            'shiftIds' => $this->shifts,
            'startDate' => $this->filterType === 'shifts' ? null : $this->startDate,
            'endDate' => $this->filterType === 'shifts' ? null : $this->endDate,
            'terminal' => $terminal,
            'tabShiftIds' => $this->tabShiftIds(),
        ];
    }

    public function getTitle(): string|Htmlable
    {
        return 'تفاصيل أداء المنتج: '.$this->product->name;
    }

    public function getHeading(): string|Htmlable
    {
        return $this->getTitle();
    }

    public function getSubheading(): ?string
    {
        $parts = [
            $this->product->category?->name ? 'التصنيف: '.$this->product->category->name : null,
            filled($this->product->barcode) ? 'الباركود: '.$this->product->barcode : null,
            $this->filterType === 'shifts'
                ? 'تصفية بالشفتات ('.count($this->shifts).' شفت محدد)'
                : 'الفترة: '.$this->startDate.' إلى '.$this->endDate,
        ];

        return implode(' | ', array_filter($parts));
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('back')
                ->label('العودة لتقرير أداء المنتجات')
                ->icon('heroicon-o-arrow-right')
                ->color('gray')
                ->url(ProductsSalesPerformanceReport::getUrl()),
        ];
    }

    /**
     * @return array<string|int, string>
     */
    public function getBreadcrumbs(): array
    {
        return [
            ProductsSalesPerformanceReport::getUrl() => ProductsSalesPerformanceReport::getNavigationLabel(),
            $this->product->name,
        ];
    }
}
