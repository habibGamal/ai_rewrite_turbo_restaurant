<?php

namespace App\Filament\Widgets\Concerns;

use App\Services\Reports\ProductDetailReportService;
use App\Services\Reports\ReportTerminalScope;

/**
 * Shared props and scope for the widgets of the product detail report. The
 * page passes the product and the report's period, shifts and sales point.
 */
trait ProductDetailWidget
{
    public int $productId = 0;

    /** @var array<int|string> */
    public array $shiftIds = [];

    public string $filterType = 'period';

    public ?string $startDate = null;

    public ?string $endDate = null;

    public ?string $terminal = null;

    /**
     * @return array{0: int, 1: ?string, 2: ?string, 3: ?array<int|string>}
     */
    protected function scope(): array
    {
        app(ReportTerminalScope::class)->setFromFilters([ReportTerminalScope::FILTER => $this->terminal]);

        return [
            $this->productId,
            $this->startDate,
            $this->endDate,
            $this->filterType === 'shifts' ? $this->shiftIds : null,
        ];
    }

    protected function details(): ProductDetailReportService
    {
        return app(ProductDetailReportService::class);
    }
}
