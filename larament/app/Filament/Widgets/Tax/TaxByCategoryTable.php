<?php

namespace App\Filament\Widgets\Tax;

use App\Services\Reports\TaxReportService;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget as BaseWidget;

class TaxByCategoryTable extends BaseWidget
{
    use InteractsWithTaxReport;

    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    protected static ?string $heading = 'الضرائب حسب الفئة';

    public function table(Table $table): Table
    {
        $scope = $this->taxReportScope();

        return $table
            ->records(fn (): array => app(TaxReportService::class)->byCategory(...$scope))
            ->columns([
                TextColumn::make('category_name')
                    ->label('الفئة')
                    ->weight('medium')
                    ->color('primary'),
                ...self::taxMoneyColumns(),
            ])
            ->paginated(false)
            ->emptyStateHeading('لا توجد مبيعات حسب الفئات')
            ->emptyStateDescription('لم تُسجل مبيعات في الفترة المحددة.')
            ->emptyStateIcon('heroicon-o-tag');
    }
}
