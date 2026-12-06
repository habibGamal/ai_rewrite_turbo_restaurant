<?php

namespace App\Services\ShiftTransfer;

use App\Models\Shift;
use App\Models\TerminalSession;

/**
 * Collects, while a split or a move runs, everything needed to undo it: the
 * previous values of every shift, drawer session and row that changed. The
 * result is the `snapshot` column of the shift_transfers log.
 */
final class TransferLedger
{
    /** Shift columns that a split or a move can change. */
    private const SHIFT_COLUMNS = ['user_id', 'start_at', 'end_at', 'business_date', 'start_cash', 'end_cash', 'real_cash', 'losses_amount', 'has_deficit', 'closed', 'updated_at'];

    /** Drawer session columns that a split or a move can change. */
    private const SESSION_COLUMNS = ['shift_id', 'user_id', 'opened_by', 'closed_by', 'opening_cash', 'expected_cash', 'closed_at', 'close_note'];

    /** @var array<int, array<string, mixed>> */
    private array $shifts = [];

    /** @var array<int, array<string, mixed>> */
    private array $sessions = [];

    /** @var list<int> */
    private array $createdSessions = [];

    /** @var array<string, array<int, array<string, mixed>>> */
    private array $rows = [];

    /** @var array<int, int> handover id => previous terminal_session_id */
    private array $handovers = [];

    /** @var array<string, list<int>> */
    private array $createdRows = [];

    /** @var array<string, true> */
    private array $dates = [];

    /** @var array<string, true> */
    private array $stockDates = [];

    public function rememberShift(Shift $shift): void
    {
        $this->shifts[$shift->getKey()] ??= $this->raw($shift, self::SHIFT_COLUMNS);
        $this->rememberDate($shift->getRawOriginal('business_date'));
    }

    public function rememberSession(TerminalSession $session): void
    {
        $this->sessions[$session->getKey()] ??= $this->raw($session, self::SESSION_COLUMNS);
    }

    public function sessionCreated(int $id): void
    {
        $this->createdSessions[] = $id;
    }

    /**
     * @param  array<string, mixed>  $previous  the columns of the row as they were
     */
    public function rememberRow(string $table, int $id, array $previous): void
    {
        $this->rows[$table][$id] ??= $previous;
    }

    /**
     * A row the operation inserted: undo deletes it.
     */
    public function rowCreated(string $table, int $id): void
    {
        $this->createdRows[$table][] = $id;
    }

    /**
     * A stock day whose daily rows or movements changed (queued as inventory_day).
     */
    public function rememberStockDate(string $date): void
    {
        $this->stockDates[substr($date, 0, 10)] = true;
        $this->rememberDate($date);
    }

    public function rememberHandover(int $id, int $sessionId): void
    {
        $this->handovers[$id] = $sessionId;
    }

    public function rememberDate(mixed $date): void
    {
        if (is_string($date) && $date !== '') {
            $this->dates[substr($date, 0, 10)] = true;
        }
    }

    /**
     * @return array<string, int> rows moved, by table
     */
    public function movedCounts(): array
    {
        return array_map('count', $this->rows) + ['sessions' => count($this->sessions) + count($this->createdSessions)];
    }

    /**
     * @return array<string, mixed>
     */
    public function toSnapshot(): array
    {
        return [
            'shifts' => $this->shifts,
            'sessions' => $this->sessions,
            'created_sessions' => $this->createdSessions,
            'rows' => $this->rows,
            'created_rows' => $this->createdRows,
            'handovers' => $this->handovers,
            'dates' => array_keys($this->dates),
            'stock_dates' => array_keys($this->stockDates),
        ];
    }

    /**
     * @param  list<string>  $columns
     * @return array<string, mixed>
     */
    private function raw(Shift|TerminalSession $model, array $columns): array
    {
        $original = $model->getRawOriginal();

        return array_intersect_key($original, array_flip($columns));
    }
}
