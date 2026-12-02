<?php

namespace App\Filament\Widgets\Returns;

use App\Filament\Widgets\Concerns\ScopesReportToTerminal;
use App\Services\ShiftsReportService;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * The returns a report page covers: those paid by the shifts its filters select
 * (a refund belongs to the shift that paid it, not the original order's).
 */
trait InteractsWithReturnsScope
{
    use ScopesReportToTerminal;

    protected function shiftScope(): QueryBuilder
    {
        return app(ShiftsReportService::class)->shiftIdsQueryFromFilters($this->pageFilters ?? []);
    }

    protected function returnsScope(): QueryBuilder
    {
        return $this->reportTerminal()->money(
            DB::table('order_returns')->whereIn('order_returns.shift_id', $this->shiftScope()),
            'order_returns.terminal_session_id',
        );
    }
}
