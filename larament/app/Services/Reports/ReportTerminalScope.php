<?php

namespace App\Services\Reports;

use App\Models\Terminal;
use App\Models\TerminalSession;
use App\Services\FeatureService;
use App\Terminals\UserTerminalLock;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * The sales point tab picked on the current-shift and shift-period reports
 * («الكل» or one sales point). Scoped per request: each report widget sets
 * it from the page filters before computing, and the report queries narrow
 * themselves through it. Null = all sales points (the reports as before).
 *
 * Orders follow `orders.terminal_id`; money rows (payments, expenses,
 * revenues, returns, external collections and settlements) follow the
 * drawer session they were taken in; opening cash is the sales point's
 * drawer sessions' opening cash.
 */
class ReportTerminalScope
{
    public const FILTER = 'terminal';

    public const ALL = 'all';

    private ?int $terminalId = null;

    private bool $bypassLock = false;

    /**
     * @param  array<string, mixed>|null  $filters
     */
    public function setFromFilters(?array $filters): void
    {
        $value = $filters[self::FILTER] ?? null;

        $this->terminalId = $value === null || $value === '' || $value === self::ALL || ! app(FeatureService::class)->multiTerminalEnabled()
            ? null
            : (int) $value;
    }

    public function set(?int $terminalId): void
    {
        $this->terminalId = $terminalId;
    }

    /**
     * Run an internal calculation (e.g. a shift's stored end_cash) across
     * all sales points regardless of any user lock.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function unscoped(callable $callback): mixed
    {
        $previousBypass = $this->bypassLock;
        $previousTerminalId = $this->terminalId;
        $this->bypassLock = true;
        $this->terminalId = null;

        try {
            return $callback();
        } finally {
            $this->bypassLock = $previousBypass;
            $this->terminalId = $previousTerminalId;
        }
    }

    public function lockedTerminalId(): ?int
    {
        if ($this->bypassLock || ! app(FeatureService::class)->multiTerminalEnabled()) {
            return null;
        }

        return UserTerminalLock::forUser();
    }

    public function id(): ?int
    {
        if (! app(FeatureService::class)->multiTerminalEnabled()) {
            return null;
        }

        return $this->lockedTerminalId() ?? $this->terminalId;
    }

    public function active(): bool
    {
        return $this->id() !== null;
    }

    /**
     * @template T of Builder
     *
     * @param  T  $query
     * @return T
     */
    public function orders(Builder $query, string $column = 'orders.terminal_id'): Builder
    {
        if (($id = $this->id()) !== null) {
            $query->where($column, $id);
        }

        return $query;
    }

    /**
     * @template T of Builder
     *
     * @param  T  $query
     * @return T
     */
    public function money(Builder $query, string $column = 'terminal_session_id'): Builder
    {
        if ($this->id() !== null) {
            $query->whereIn($column, $this->sessionIds());
        }

        return $query;
    }

    public function sessionIds(): QueryBuilder
    {
        return DB::table('terminal_sessions')
            ->select('terminal_sessions.id')
            ->where('terminal_sessions.terminal_id', $this->id());
    }

    /**
     * Opening cash of the picked sales point's drawer sessions in these shifts.
     *
     * @param  QueryBuilder|array<int|string>  $shiftIds
     */
    public function openingCash(QueryBuilder|array $shiftIds): float
    {
        return (float) TerminalSession::query()
            ->where('terminal_id', $this->id())
            ->whereIn('shift_id', $shiftIds instanceof QueryBuilder ? clone $shiftIds : $shiftIds)
            ->sum('opening_cash');
    }

    /**
     * Tabs for the reports: «الكل» plus each sales point that had a drawer
     * session in these shifts (or every sales point when $shiftIds is null).
     * For a locked user, always includes the locked sales point and stays
     * visible even when only one sales point is present.
     *
     * @param  QueryBuilder|array<int|string>|null  $shiftIds
     * @return array<string, string>
     */
    public static function tabs(QueryBuilder|array|null $shiftIds = null): array
    {
        if (! app(FeatureService::class)->multiTerminalEnabled()) {
            return [];
        }

        $lockedId = app(self::class)->lockedTerminalId();

        $query = Terminal::query()->orderBy('sort')->orderBy('id');

        if ($shiftIds !== null) {
            $sessionTerminals = TerminalSession::query()
                ->select('terminal_id')
                ->whereIn('shift_id', $shiftIds instanceof QueryBuilder ? clone $shiftIds : $shiftIds);

            $query->where(function ($sub) use ($sessionTerminals, $lockedId): void {
                $sub->whereIn('id', $sessionTerminals);
                if ($lockedId !== null) {
                    $sub->orWhere('id', $lockedId);
                }
            });
        }

        $terminals = $query->pluck('name', 'id');

        if ($lockedId === null && $terminals->count() < 2) {
            return [];
        }

        if ($terminals->isEmpty()) {
            return [];
        }

        return [self::ALL => 'الكل'] + $terminals->mapWithKeys(fn (string $name, int $id): array => [(string) $id => $name])->all();
    }
}
