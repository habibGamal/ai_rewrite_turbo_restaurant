<?php

namespace App\Filament\Widgets;

use App\Filament\Widgets\Concerns\ScopesReportToTerminal;
use App\Orders\PaymentMethodCatalog;
use App\Services\ChannelPerformanceReportService;
use App\Services\Reports\Channels\ChannelReportFilters;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Filament\Widgets\Widget;

/**
 * «طرق الدفع لكل قناة»: how much of each channel was paid across configured
 * active and historically active payment methods, ordered by sort_order.
 */
class ChannelPaymentsWidget extends Widget
{
    use InteractsWithPageFilters;
    use ScopesReportToTerminal;

    protected static bool $isLazy = false;

    protected ?string $pollingInterval = null;

    protected string $view = 'filament.widgets.channel-payments';

    protected int|string|array $columnSpan = 'full';

    public const METHOD_COLORS = ['cash' => '#16a34a', 'card' => '#2563eb', 'talabat_card' => '#f97316'];

    /** @var list<string> */
    public const EXTRA_COLORS = [
        '#a855f7',
        '#06b6d4',
        '#eab308',
        '#ec4899',
        '#14b8a6',
        '#8b5cf6',
        '#ef4444',
        '#84cc16',
    ];

    public static function colorFor(string $code): string
    {
        return self::METHOD_COLORS[$code]
            ?? self::EXTRA_COLORS[abs(crc32($code)) % count(self::EXTRA_COLORS)];
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $this->reportTerminal();

        $service = app(ChannelPerformanceReportService::class);
        $filters = ChannelReportFilters::fromArray($this->pageFilters);
        $mix = $service->paymentMix($filters);

        $rows = [];
        foreach ($service->channelRows($filters) as $code => $row) {
            if (isset($mix[$code])) {
                $rows[] = ['label' => $row['label'], 'chart' => $row['chart'], ...$mix[$code]];
            }
        }

        $usedCodes = collect($rows)
            ->flatMap(fn (array $row): array => array_keys($row['methods']))
            ->map(fn (mixed $code): string => (string) $code)
            ->unique()
            ->values()
            ->all();

        $summary = app(PaymentMethodCatalog::class)->summarizeAmounts([], $usedCodes);

        $methods = [];
        $colors = [];
        foreach ($summary as $entry) {
            $code = (string) $entry['code'];
            $methods[$code] = (string) $entry['label'];
            $colors[$code] = self::colorFor($code);
        }

        return ['rows' => $rows, 'methods' => $methods, 'colors' => $colors];
    }
}
