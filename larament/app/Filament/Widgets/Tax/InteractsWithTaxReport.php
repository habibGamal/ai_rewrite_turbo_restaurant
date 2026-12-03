<?php

namespace App\Filament\Widgets\Tax;

use App\Filament\Widgets\Concerns\ScopesReportToTerminal;
use App\Services\Reports\TaxReportService;
use Filament\Tables\Columns\TextColumn;
use Filament\Widgets\Concerns\InteractsWithPageFilters;

trait InteractsWithTaxReport
{
    use InteractsWithPageFilters;
    use ScopesReportToTerminal;

    /**
     * @return array{0: ?string, 1: ?string, 2: ?array<int|string>}
     */
    protected function taxReportScope(): array
    {
        $this->reportTerminal();

        return TaxReportService::scopeFromFilters($this->pageFilters);
    }

    /**
     * @return list<TextColumn>
     */
    protected static function taxMoneyColumns(): array
    {
        return [
            TextColumn::make('taxable_net_sales')
                ->label('صافي المبيعات الخاضع')
                ->money('EGP')
                ->alignCenter(),
            TextColumn::make('tax_collected')
                ->label('الضريبة المحصلة')
                ->money('EGP')
                ->alignCenter()
                ->color('success'),
            TextColumn::make('tax_refunded')
                ->label('الضريبة المستردة')
                ->money('EGP')
                ->alignCenter()
                ->color('danger'),
            TextColumn::make('net_tax')
                ->label('صافي الضريبة')
                ->money('EGP')
                ->alignCenter()
                ->weight('bold')
                ->color('primary'),
        ];
    }
}
