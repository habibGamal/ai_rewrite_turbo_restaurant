<?php

namespace App\Filament\Widgets\Tax;

use App\Services\Reports\TaxReportService;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget as BaseWidget;

class TaxByRuleTable extends BaseWidget
{
    use InteractsWithTaxReport;

    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    protected static ?string $heading = 'الضرائب حسب القاعدة';

    public function table(Table $table): Table
    {
        $scope = $this->taxReportScope();

        return $table
            ->records(fn (): array => app(TaxReportService::class)->byRule(...$scope))
            ->columns([
                TextColumn::make('rule_name')
                    ->label('القاعدة')
                    ->weight('medium')
                    ->color('primary'),
                TextColumn::make('rate_label')
                    ->label('النسبة')
                    ->alignCenter(),
                ...self::taxMoneyColumns(),
            ])
            ->paginated(false)
            ->emptyStateHeading('لا توجد قواعد ضرائب مسجلة')
            ->emptyStateDescription('لم تُطبق قواعد ضرائب في الفترة المحددة.')
            ->emptyStateIcon('heroicon-o-clipboard-document-list');
    }
}
