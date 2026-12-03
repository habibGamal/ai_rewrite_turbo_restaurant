<?php

namespace App\Filament\Widgets\Tax;

use App\Services\Reports\TaxReportService;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget as BaseWidget;

class TaxByRateTable extends BaseWidget
{
    use InteractsWithTaxReport;

    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    protected static ?string $heading = 'ملخص الضرائب حسب النسبة';

    public function table(Table $table): Table
    {
        $scope = $this->taxReportScope();

        return $table
            ->records(fn (): array => app(TaxReportService::class)->byRate(...$scope))
            ->columns([
                TextColumn::make('rate_label')
                    ->label('نسبة الضريبة')
                    ->weight('medium')
                    ->color('primary'),
                ...self::taxMoneyColumns(),
            ])
            ->paginated(false)
            ->emptyStateHeading('لا توجد بيانات ضرائب')
            ->emptyStateDescription('لم تُسجل مبيعات أو مرتجعات في الفترة المحددة.')
            ->emptyStateIcon('heroicon-o-receipt-percent');
    }
}
