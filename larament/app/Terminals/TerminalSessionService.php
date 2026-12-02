<?php

namespace App\Terminals;

use App\Models\PaymentMethod;
use App\Models\Shift;
use App\Models\Terminal;
use App\Models\TerminalSession;
use App\Models\TerminalSessionHandover;
use App\Models\User;
use App\Services\ShiftService;
use Illuminate\Support\Facades\DB;

/**
 * Opens and closes drawer sessions and works out what should be in a drawer.
 *
 * Expected cash of a session uses the same formula as the shift's
 * «النقدية المتاحة», filtered to the rows that session took:
 * opening cash + cash payments + external cash collections + cash revenues
 * − seller settlements − expenses − cash refunds.
 * The shift's figure is the sum of its sessions.
 */
class TerminalSessionService
{
    public function __construct(private readonly TerminalSessionResolver $resolver) {}

    /**
     * The session a shift gets on the hidden default drawer: opened with the
     * shift's opening cash by whoever started the shift.
     */
    public function openDefault(Shift $shift, ?User $user = null): TerminalSession
    {
        return $this->openOn($shift, Terminal::default(), $user, (float) ($shift->start_cash ?? 0));
    }

    public function openOn(Shift $shift, Terminal $terminal, ?User $user, float $openingCash): TerminalSession
    {
        $userId = $user?->getKey() ?? $shift->user_id;
        $closed = (bool) $shift->closed || $shift->end_at !== null;

        $session = TerminalSession::query()->create([
            'shift_id' => $shift->getKey(),
            'terminal_id' => $terminal->getKey(),
            'user_id' => $userId,
            'opened_by' => $userId,
            'opening_cash' => $openingCash,
            'opened_at' => $closed ? ($shift->start_at ?? now()) : now(),
            // A shift that is already closed (made before drawers existed)
            // gets a closed session carrying its recorded expected cash.
            'closed_at' => $closed ? ($shift->end_at ?? now()) : null,
            'closed_by' => $closed ? $userId : null,
            'expected_cash' => $closed ? $shift->end_cash : null,
        ]);

        $this->resolver->flush();

        return $session;
    }

    /**
     * Open a drawer for a cashier. The first drawer of the day opens the
     * store shift; later drawers join it and add their opening cash to the
     * shift's opening cash, so the shift stays the sum of its drawers.
     *
     * @throws TerminalException
     */
    public function openDrawer(Terminal $terminal, User $user, float $openingCash): TerminalSession
    {
        if (! UserTerminalLock::allowsTerminal($user, (int) $terminal->getKey())) {
            throw new TerminalException(UserTerminalLock::denialMessage($user));
        }

        return DB::transaction(function () use ($terminal, $user, $openingCash): TerminalSession {
            $shifts = app(ShiftService::class);
            $shift = $shifts->getCurrentShift();

            if ($shift === null) {
                $shift = $shifts->startShift($openingCash, $user, $terminal);

                return $shift->terminalSessions()->where('terminal_id', $terminal->getKey())->open()->firstOrFail();
            }

            $shift = Shift::query()->lockForUpdate()->findOrFail($shift->getKey());

            if (! $terminal->is_active) {
                throw new TerminalException('منفذ البيع هذا موقوف.');
            }

            if ($this->openSessionOn($shift, $terminal) !== null) {
                throw new TerminalException('منفذ البيع هذا مفتوح بالفعل.');
            }

            $elsewhere = $this->openSessionOf($shift, $user);
            if ($elsewhere !== null) {
                throw new TerminalException('لديك منفذ بيع آخر مفتوح ('.$elsewhere->terminal->name.'). أغلقه أولاً.');
            }

            $session = $this->openOn($shift, $terminal, $user, $openingCash);

            $shift->forceFill(['start_cash' => round((float) $shift->start_cash + $openingCash, 2)])->save();

            return $session;
        });
    }

    /**
     * Another cashier takes over an open drawer. The session carries on;
     * only the signed-in cashier changes and the handover is recorded.
     *
     * @throws TerminalException
     */
    public function handover(TerminalSession $session, User $to, ?string $note = null): TerminalSessionHandover
    {
        return DB::transaction(function () use ($session, $to, $note): TerminalSessionHandover {
            $session = TerminalSession::query()->lockForUpdate()->with('terminal')->findOrFail($session->getKey());

            if (! UserTerminalLock::allowsTerminal($to, (int) $session->terminal_id)) {
                throw new TerminalException(UserTerminalLock::denialMessage($to));
            }

            if (! $session->isOpen()) {
                throw new TerminalException('منفذ البيع هذا مغلق.');
            }

            $elsewhere = TerminalSession::query()
                ->where('shift_id', $session->shift_id)
                ->where('user_id', $to->getKey())
                ->whereKeyNot($session->getKey())
                ->open()
                ->with('terminal')
                ->first();
            if ($elsewhere !== null) {
                throw new TerminalException('لديك منفذ بيع آخر مفتوح ('.$elsewhere->terminal->name.'). أغلقه أولاً.');
            }

            $handover = $session->handovers()->create([
                'from_user_id' => $session->user_id,
                'to_user_id' => $to->getKey(),
                'note' => $note,
                'handed_at' => now(),
            ]);

            $session->forceFill(['user_id' => $to->getKey()])->save();
            $this->resolver->flush();

            return $handover;
        });
    }

    public function openSessionOn(Shift $shift, Terminal $terminal): ?TerminalSession
    {
        return TerminalSession::query()
            ->where('shift_id', $shift->getKey())
            ->where('terminal_id', $terminal->getKey())
            ->open()
            ->first();
    }

    public function openSessionOf(Shift $shift, User $user): ?TerminalSession
    {
        return TerminalSession::query()
            ->where('shift_id', $shift->getKey())
            ->where('user_id', $user->getKey())
            ->open()
            ->with('terminal')
            ->first();
    }

    /**
     * Close every open session of a shift, recording its expected cash.
     */
    public function closeAllOpen(Shift $shift, ?User $by = null): void
    {
        TerminalSession::query()
            ->where('shift_id', $shift->getKey())
            ->open()
            ->get()
            ->each(fn (TerminalSession $session) => $this->close($session, $by));
    }

    public function close(TerminalSession $session, ?User $by = null, ?string $note = null): TerminalSession
    {
        $session->forceFill([
            'expected_cash' => $this->expectedCash($session),
            'closed_at' => now(),
            'closed_by' => $by?->getKey() ?? auth()->id() ?? $session->user_id,
            'close_note' => $note,
        ])->save();

        $this->resolver->flush();

        return $session;
    }

    /**
     * Refresh the recorded expected cash of a shift's closed sessions (after
     * its money was edited from «مصروفات وإيرادات الورديات»).
     */
    public function recomputeClosed(Shift $shift): void
    {
        TerminalSession::query()
            ->where('shift_id', $shift->getKey())
            ->whereNotNull('closed_at')
            ->get()
            ->each(fn (TerminalSession $session) => $session->forceFill([
                'expected_cash' => $this->expectedCash($session),
            ])->save());
    }

    /**
     * The cash a drawer took and paid out, by kind, and what should be in it
     * now: opening + cash in − cash out (no counting).
     *
     * @return array{opening: float, payments: float, external: float, revenues: float, settlements: float, expenses: float, refunds: float, cash_in: float, cash_out: float, expected: float}
     */
    public function breakdown(TerminalSession $session): array
    {
        $id = $session->getKey();

        $payments = (float) DB::table('payments')
            ->where('terminal_session_id', $id)
            ->where('method', PaymentMethod::CODE_CASH)
            ->sum('amount');

        $external = (float) DB::table('external_order_collections')
            ->where('terminal_session_id', $id)
            ->where('method', PaymentMethod::CODE_CASH)
            ->sum('amount');

        $revenues = (float) DB::table('revenues')
            ->where('terminal_session_id', $id)
            ->where('method', 'cash')
            ->sum('amount');

        $settlements = (float) DB::table('external_seller_settlements')
            ->where('terminal_session_id', $id)
            ->sum('amount');

        $expenses = (float) DB::table('expenses')
            ->where('terminal_session_id', $id)
            ->sum('amount');

        $refunds = (float) DB::table('refunds')
            ->whereIn('order_return_id', DB::table('order_returns')->where('terminal_session_id', $id)->select('id'))
            ->where('method', PaymentMethod::CODE_CASH)
            ->sum('amount');

        $opening = (float) $session->opening_cash;
        $cashIn = $payments + $external + $revenues;
        $cashOut = $settlements + $expenses + $refunds;

        return [
            'opening' => $opening,
            'payments' => round($payments, 2),
            'external' => round($external, 2),
            'revenues' => round($revenues, 2),
            'settlements' => round($settlements, 2),
            'expenses' => round($expenses, 2),
            'refunds' => round($refunds, 2),
            'cash_in' => round($cashIn, 2),
            'cash_out' => round($cashOut, 2),
            'expected' => round($opening + $cashIn - $cashOut, 2),
        ];
    }

    /**
     * What should be in the drawer: opening cash + cash payments + cash
     * external collections + cash revenues − seller settlements − expenses −
     * cash refunds, all taken by this drawer session.
     */
    public function expectedCash(TerminalSession $session): float
    {
        return $this->breakdown($session)['expected'];
    }
}
