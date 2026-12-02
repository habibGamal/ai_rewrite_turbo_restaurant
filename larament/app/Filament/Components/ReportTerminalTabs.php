<?php

namespace App\Filament\Components;

use App\Services\Reports\ReportTerminalScope;
use App\Terminals\UserTerminalLock;
use Closure;
use Filament\Forms\Components\ToggleButtons;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * The sales point tabs at the top of sales and money reports: «الكل» and
 * one tab per sales point (in the report's shifts when $shiftIds is given,
 * or every sales point otherwise). Hidden while there is at most one sales
 * point, unless the signed-in user is locked to a sales point.
 */
class ReportTerminalTabs
{
    /**
     * @param  (Closure(): (QueryBuilder|array<int|string>))|null  $shiftIds
     */
    public static function make(?Closure $shiftIds = null): ToggleButtons
    {
        $options = fn (): array => ReportTerminalScope::tabs($shiftIds !== null ? $shiftIds() : null);

        return ToggleButtons::make(ReportTerminalScope::FILTER)
            ->label('منفذ البيع')
            ->hiddenLabel()
            ->options($options)
            ->default(fn (): string => ($locked = UserTerminalLock::forUser()) !== null ? (string) $locked : ReportTerminalScope::ALL)
            ->formatStateUsing(fn (mixed $state): mixed => ($locked = UserTerminalLock::forUser()) !== null ? (string) $locked : $state)
            ->afterStateHydrated(function (ToggleButtons $component): void {
                if (($locked = UserTerminalLock::forUser()) !== null) {
                    $component->state((string) $locked);
                }
            })
            ->disableOptionWhen(fn (mixed $value): bool => ($locked = UserTerminalLock::forUser()) !== null && (string) $value !== (string) $locked)
            ->grouped()
            ->live()
            ->columnSpanFull()
            ->visible(fn (): bool => $options() !== []);
    }
}
