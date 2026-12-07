<?php

namespace App\Services\ShiftTransfer;

use App\Core\Audit\AuditLogger;
use App\Enums\AuditAction;
use App\Enums\OrderStatus;
use App\Models\AuditLog;
use App\Models\Expense;
use App\Models\ExternalOrder;
use App\Models\Order;
use App\Models\OrderReturn;
use App\Models\Payment;
use App\Models\PlatformConnection;
use App\Models\Revenue;
use App\Models\Shift;
use App\Models\ShiftTransfer;
use App\Models\TerminalSession;
use App\Models\TerminalSessionHandover;
use App\Models\User;
use App\Sync\DateDocument;
use App\Sync\DocumentType;
use App\Sync\Outbox;
use App\Terminals\TerminalSessionResolver;
use App\Terminals\TerminalSessionService;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The vendor's tools for a shift that ran too long or holds the wrong orders:
 * «تقسيم وردية» (cut a closed shift in two at a time) and «نقل طلبات» (move
 * chosen orders from one closed shift to another).
 *
 * One engine for both. Each operation runs in one transaction with the shifts
 * locked, moves rows with bulk updates (no model events), recomputes the cash
 * of both shifts with the closing formula, writes an audit row, keeps a
 * snapshot of every changed value in `shift_transfers` so it can be undone, and
 * queues the changed documents for the platform explicitly (bulk updates skip
 * the sync observer). The preview runs the same code and rolls back.
 */
class ShiftTransferService
{
    public const CONTEXT_SPLIT = 'shift_split';

    public const CONTEXT_MOVE = 'shift_order_move';

    /** Tables whose rows carry shift_id and move with the shift that took them. */
    private const MONEY_TABLES = [
        'payments',
        'expenses',
        'revenues',
        'order_returns',
        'external_order_collections',
        'external_seller_settlements',
    ];

    /** Tables checked before an undo for rows added to the shifts afterwards. */
    private const UNDO_GUARD_TABLES = ['orders', ...self::MONEY_TABLES, 'terminal_sessions'];

    public function __construct(
        private readonly TerminalSessionService $sessions,
        private readonly ShiftFigures $figures,
        private readonly StockDayTransfer $stock,
    ) {}

    // ------------------------------------------------------------------
    // Split
    // ------------------------------------------------------------------

    /**
     * The best place to cut: the middle of the longest pause between two
     * consecutive orders (usually the night). Without two orders, the middle
     * of the shift.
     */
    public function suggestCut(Shift $shift): ?Carbon
    {
        if ($shift->start_at === null || $shift->end_at === null) {
            return null;
        }

        $times = DB::table('orders')
            ->where('shift_id', $shift->getKey())
            ->whereNotNull('created_at')
            ->orderBy('created_at')
            ->pluck('created_at')
            ->map(fn ($value): Carbon => Carbon::parse($value));

        $cut = null;
        $longest = 0;
        for ($i = 1; $i < $times->count(); $i++) {
            $gap = (int) $times[$i - 1]->diffInSeconds($times[$i], true);
            if ($gap > $longest) {
                $longest = $gap;
                $cut = $times[$i - 1]->copy()->addSeconds(intdiv($gap, 2));
            }
        }

        $cut ??= $shift->start_at->copy()->addSeconds(intdiv((int) $shift->start_at->diffInSeconds($shift->end_at, true), 2));
        $cut = $cut->copy()->startOfMinute();

        return $cut->gt($shift->start_at) && $cut->lt($shift->end_at) ? $cut : null;
    }

    /**
     * @throws ShiftTransferException
     */
    public function previewSplit(Shift $shift, Carbon $cut, ?int $newCashierId = null): TransferPreview
    {
        return $this->dryRun(fn (): array => $this->performSplit($shift, $cut, $newCashierId))['preview'];
    }

    /**
     * @throws ShiftTransferException
     */
    public function split(Shift $shift, Carbon $cut, string $reason, ?int $newCashierId = null, ?User $by = null): ShiftTransfer
    {
        $reason = $this->requireReason($reason);

        return DB::transaction(function () use ($shift, $cut, $reason, $newCashierId, $by): ShiftTransfer {
            $result = $this->performSplit($shift, $cut, $newCashierId, $reason);

            /** @var Shift $source */
            $source = $result['source'];
            /** @var Shift $target */
            $target = $result['target'];

            $transfer = ShiftTransfer::query()->create([
                'kind' => ShiftTransfer::KIND_SPLIT,
                'source_shift_id' => $source->getKey(),
                'target_shift_id' => $target->getKey(),
                'created_shift' => true,
                'cut_at' => $result['cut'],
                'reason' => $reason,
                'user_id' => ($by ?? Auth::user())?->getKey(),
                'snapshot' => $result['snapshot'],
            ]);

            $this->queueSync($result['snapshot'], [$source->getKey(), $target->getKey()], [$target->business_date?->toDateString()]);

            return $transfer;
        });
    }

    /**
     * @return array{source: Shift, target: Shift, cut: CarbonInterface, snapshot: array<string, mixed>, preview: TransferPreview}
     */
    private function performSplit(Shift $shift, Carbon $cut, ?int $cashierId, ?string $reason = null): array
    {
        /** @var Shift $source */
        $source = Shift::query()->lockForUpdate()->findOrFail($shift->getKey());

        if (! $this->isClosed($source)) {
            throw new ShiftTransferException('لا يمكن تقسيم وردية مفتوحة. يُرجى إغلاقها أولًا.');
        }

        $cut = Carbon::instance($cut)->timezone(config('app.timezone'))->setMicrosecond(0);
        if ($cut->lte($source->start_at) || $cut->gte($source->end_at)) {
            throw new ShiftTransferException('يجب أن يقع وقت القطع بعد بداية الوردية وقبل نهايتها.');
        }

        if ($cashierId !== null && ! User::query()->whereKey($cashierId)->exists()) {
            throw new ShiftTransferException('الكاشير المحدد للوردية الجديدة غير موجود.');
        }

        $cutSql = $cut->format('Y-m-d H:i:s');
        $ledger = new TransferLedger;
        $ledger->rememberShift($source);
        $before = $this->figures->of($source);
        $warnings = $this->splitWarnings($source, $cutSql);

        $newCashierId = $cashierId
            ?? DB::table('orders')->where('shift_id', $source->getKey())->where('created_at', '>=', $cutSql)->orderBy('created_at')->orderBy('id')->value('user_id')
            ?? $source->user_id;

        $businessDate = $cut->toDateString();
        $sourceDate = $source->business_date?->toDateString();
        $stock = ['status' => 'none'];
        if ($sourceDate !== null && $sourceDate !== $businessDate) {
            ['stock' => $stock, 'warning' => $stockWarning] = $this->stock->split($sourceDate, $businessDate, $cutSql, $ledger);
            if ($stockWarning !== null) {
                $warnings[] = $stockWarning;
            }
        }

        $target = new Shift;
        $target->forceFill([
            'uuid' => (string) Str::uuid(),
            'user_id' => $newCashierId,
            'start_at' => $cut,
            'end_at' => $source->end_at,
            'business_date' => $businessDate,
            'start_cash' => 0,
            'end_cash' => 0,
            'real_cash' => $source->real_cash,
            'losses_amount' => 0,
            'has_deficit' => false,
            'closed' => true,
        ])->saveQuietly();
        $ledger->rememberDate($businessDate);

        [$carried, $movedSessions] = $this->splitSessions($source, $target, $cut, $ledger);
        $sessionFor = $this->sessionMapper($target, $carried, $movedSessions);

        $moved = [];
        // Decided before the orders move, while every order still points at the source shift.
        $paymentRows = $this->splitPaymentRows($source, $cutSql);
        foreach (['orders', ...self::MONEY_TABLES] as $table) {
            $rows = $table === 'payments'
                ? $paymentRows
                : DB::table($table)
                    ->where('shift_id', $source->getKey())
                    ->where('created_at', '>=', $cutSql)
                    ->get($table === 'orders' ? ['id'] : ['id', 'terminal_session_id']);

            $this->moveRows($table, $rows, $target->getKey(), $source->getKey(), $table === 'orders' ? null : $sessionFor, $ledger);
            $moved[$table] = $rows->count();
        }

        $this->moveAuditLogs(
            DB::table('audit_logs')->where('shift_id', $source->getKey())->where('created_at', '>=', $cutSql)->get(['id', 'business_date']),
            $source->getKey(),
            $target->getKey(),
            $businessDate,
            $ledger,
        );

        // Drawer cash after the rows moved: a drawer that crossed the cut closes
        // at the cut and its twin opens with what it held.
        foreach ($carried as $oldId => $newId) {
            $old = TerminalSession::query()->findOrFail($oldId);
            $old->forceFill(['expected_cash' => $this->sessions->expectedCash($old)])->saveQuietly();

            $twin = TerminalSession::query()->findOrFail($newId);
            $twin->forceFill(['opening_cash' => $old->expected_cash])->saveQuietly();
            $twin->forceFill(['expected_cash' => $this->sessions->expectedCash($twin)])->saveQuietly();
        }

        $movedOpening = round((float) TerminalSession::query()->whereIn('id', $movedSessions)->sum('opening_cash'), 2);

        $source->forceFill([
            'end_at' => $cut,
            'start_cash' => round((float) $source->start_cash - $movedOpening, 2),
        ])->saveQuietly();
        $sourceEnd = $this->figures->expectedCash($source);
        $source->forceFill([
            'end_cash' => $sourceEnd,
            // The drawer was not counted at the cut: counted cash = expected.
            'real_cash' => $sourceEnd,
            'losses_amount' => 0,
            'has_deficit' => false,
        ])->saveQuietly();

        $target->forceFill(['start_cash' => round($sourceEnd + $movedOpening, 2)])->saveQuietly();
        $targetEnd = $this->figures->expectedCash($target);
        $realCash = $target->real_cash !== null ? round((float) $target->real_cash, 2) : $targetEnd;
        $difference = round($targetEnd - $realCash, 2);
        $target->forceFill([
            'end_cash' => $targetEnd,
            'real_cash' => $realCash,
            'losses_amount' => $difference,
            'has_deficit' => $difference > 0,
        ])->saveQuietly();

        app(TerminalSessionResolver::class)->flush();

        $after = [
            'source' => $this->figures->of($source->refresh()),
            'target' => $this->figures->of($target->refresh()),
        ];

        $this->auditShift($source, $before, $after['source'], $reason, self::CONTEXT_SPLIT, [
            'cut_at' => $cutSql,
            'new_shift_id' => $target->getKey(),
            'new_shift_uuid' => $target->uuid,
        ]);

        return [
            'source' => $source,
            'target' => $target,
            'cut' => $cut,
            'snapshot' => $ledger->toSnapshot(),
            'preview' => new TransferPreview(
                ShiftTransfer::KIND_SPLIT,
                ['source' => $before, 'target' => null],
                $after,
                $warnings,
                [],
                $moved + ['audit_logs' => count($ledger->toSnapshot()['rows']['audit_logs'] ?? []), 'sessions' => count($carried) + count($movedSessions)],
                $stock,
            ),
        ];
    }

    /**
     * Payments that move to the new shift: a payment of an order of this shift
     * goes with its order (by the order's time); one that collects an order of
     * another shift (or none) follows its own time. A payment that stays keeps
     * its drawer session.
     *
     * @return Collection<int, \stdClass>
     */
    private function splitPaymentRows(Shift $source, string $cutSql): Collection
    {
        return DB::table('payments')
            ->leftJoin('orders', 'orders.id', '=', 'payments.order_id')
            ->where('payments.shift_id', $source->getKey())
            ->where(function ($query) use ($source, $cutSql): void {
                $query->where(fn ($q) => $q->where('orders.shift_id', $source->getKey())->where('orders.created_at', '>=', $cutSql))
                    ->orWhere(fn ($q) => $q
                        ->where(fn ($o) => $o->whereNull('orders.id')->orWhere('orders.shift_id', '!=', $source->getKey()))
                        ->where('payments.created_at', '>=', $cutSql));
            })
            ->get(['payments.id as id', 'payments.terminal_session_id as terminal_session_id', 'payments.created_at as created_at']);
    }

    /**
     * Orders opened before the cut but paid after it (their payment stays with
     * them), and returns made after it for earlier orders (they follow their own time).
     *
     * @return list<string>
     */
    private function splitWarnings(Shift $source, string $cutSql): array
    {
        $warnings = [];

        $paidLater = DB::table('payments')
            ->join('orders', 'orders.id', '=', 'payments.order_id')
            ->where('payments.shift_id', $source->getKey())
            ->where('orders.shift_id', $source->getKey())
            ->where('payments.created_at', '>=', $cutSql)
            ->where('orders.created_at', '<', $cutSql)
            ->distinct()
            ->count('orders.id');
        if ($paidLater > 0) {
            $warnings[] = "{$paidLater} طلبًا أُنشئ قبل وقت القطع وسُدّد بعده: تبقى دفعته معه في الوردية الأولى.";
        }

        $returnedLater = DB::table('order_returns')
            ->join('orders', 'orders.id', '=', 'order_returns.order_id')
            ->where('order_returns.shift_id', $source->getKey())
            ->where('order_returns.created_at', '>=', $cutSql)
            ->where('orders.created_at', '<', $cutSql)
            ->count('order_returns.id');
        if ($returnedLater > 0) {
            $warnings[] = "{$returnedLater} مرتجعًا بعد وقت القطع لطلبات سابقة له: يُحسب المرتجع في الوردية الثانية التي دفعت المبلغ.";
        }

        return $warnings;
    }

    /**
     * Drawer sessions of a split: one that opened after the cut moves whole; one
     * that crosses the cut is closed at the cut and gets a twin in the new shift
     * on the same sales point, which takes the handovers made after the cut.
     *
     * @return array{0: array<int, int>, 1: list<int>} the twins (old id => new id) and the sessions that moved whole
     */
    private function splitSessions(Shift $source, Shift $target, CarbonInterface $cut, TransferLedger $ledger): array
    {
        $carried = [];
        $moved = [];

        $sessions = TerminalSession::query()->where('shift_id', $source->getKey())->orderBy('opened_at')->orderBy('id')->get();

        foreach ($sessions as $session) {
            if ($session->opened_at->gte($cut)) {
                $ledger->rememberSession($session);
                $session->forceFill(['shift_id' => $target->getKey()])->saveQuietly();
                $moved[] = $session->getKey();

                continue;
            }

            if ($session->closed_at !== null && $session->closed_at->lte($cut)) {
                continue;
            }

            $ledger->rememberSession($session);
            $handovers = TerminalSessionHandover::query()->where('terminal_session_id', $session->getKey())->orderBy('handed_at')->orderBy('id')->get();
            $after = $handovers->filter(fn (TerminalSessionHandover $h): bool => $h->handed_at->gte($cut));
            $before = $handovers->reject(fn (TerminalSessionHandover $h): bool => $h->handed_at->gte($cut));
            $userAtCut = match (true) {
                $before->isNotEmpty() => $before->last()->to_user_id,
                $after->isNotEmpty() => $after->first()->from_user_id ?? $session->user_id,
                default => $session->user_id,
            };

            $twin = new TerminalSession;
            $twin->forceFill([
                'uuid' => (string) Str::uuid(),
                'shift_id' => $target->getKey(),
                'terminal_id' => $session->terminal_id,
                'user_id' => $session->user_id,
                'opened_by' => $userAtCut,
                'closed_by' => $session->closed_by ?? $session->user_id,
                'opening_cash' => 0,
                'expected_cash' => null,
                'opened_at' => $cut,
                'closed_at' => $session->closed_at ?? $source->end_at,
                'close_note' => $session->close_note,
            ])->saveQuietly();
            $ledger->sessionCreated($twin->getKey());

            foreach ($after as $handover) {
                $ledger->rememberHandover($handover->getKey(), $session->getKey());
                DB::table('terminal_session_handovers')->where('id', $handover->getKey())->update(['terminal_session_id' => $twin->getKey()]);
            }

            $session->forceFill([
                'user_id' => $userAtCut,
                'closed_at' => $cut,
                'closed_by' => $session->closed_by ?? $session->user_id,
                'close_note' => 'أُغلق تلقائيًا عند تقسيم الوردية.',
            ])->saveQuietly();

            $carried[$session->getKey()] = $twin->getKey();
        }

        return [$carried, $moved];
    }

    /**
     * Where a row that moved into the new shift now belongs: the twin of its
     * drawer, the drawer itself when it moved whole, otherwise any drawer of the
     * new shift on the same sales point.
     *
     * @param  array<int, int>  $carried
     * @param  list<int>  $movedSessions
     * @return Closure(?int, string): ?int
     */
    private function sessionMapper(Shift $target, array $carried, array $movedSessions): Closure
    {
        $terminals = TerminalSession::query()
            ->whereIn('id', [...array_keys($carried), ...$movedSessions])
            ->pluck('terminal_id', 'id');
        $own = TerminalSession::query()->where('shift_id', $target->getKey())->orderBy('opened_at')->orderBy('id')->pluck('terminal_id', 'id');

        return function (?int $old, string $createdAt) use ($carried, $movedSessions, $terminals, $own): ?int {
            if ($old === null) {
                return null;
            }

            if (isset($carried[$old])) {
                return $carried[$old];
            }

            if (in_array($old, $movedSessions, true)) {
                return $old;
            }

            $terminal = $terminals[$old] ?? DB::table('terminal_sessions')->where('id', $old)->value('terminal_id');

            return $own->filter(fn ($terminalId): bool => $terminalId == $terminal)->keys()->first() ?? $own->keys()->first();
        };
    }

    // ------------------------------------------------------------------
    // Move orders
    // ------------------------------------------------------------------

    /**
     * @param  list<int|string>  $orderIds
     *
     * @throws ShiftTransferException
     */
    public function previewMove(Shift $source, Shift $target, array $orderIds): TransferPreview
    {
        return $this->dryRun(fn (): array => $this->performMove($source, $target, $orderIds))['preview'];
    }

    /**
     * @param  list<int|string>  $orderIds
     *
     * @throws ShiftTransferException
     */
    public function moveOrders(Shift $source, Shift $target, array $orderIds, string $reason, ?User $by = null): ShiftTransfer
    {
        $reason = $this->requireReason($reason);

        return DB::transaction(function () use ($source, $target, $orderIds, $reason, $by): ShiftTransfer {
            $result = $this->performMove($source, $target, $orderIds, $reason);

            $transfer = ShiftTransfer::query()->create([
                'kind' => ShiftTransfer::KIND_MOVE_ORDERS,
                'source_shift_id' => $source->getKey(),
                'target_shift_id' => $target->getKey(),
                'created_shift' => false,
                'cut_at' => null,
                'reason' => $reason,
                'user_id' => ($by ?? Auth::user())?->getKey(),
                'snapshot' => $result['snapshot'],
            ]);

            $this->queueSync($result['snapshot'], [$source->getKey(), $target->getKey()], []);

            return $transfer;
        });
    }

    /**
     * @param  list<int|string>  $orderIds
     * @return array{snapshot: array<string, mixed>, preview: TransferPreview}
     */
    private function performMove(Shift $sourceShift, Shift $targetShift, array $orderIds, ?string $reason = null): array
    {
        if ($sourceShift->getKey() === $targetShift->getKey()) {
            throw new ShiftTransferException('لا يمكن نقل الطلبات إلى الوردية نفسها.');
        }

        $ids = array_values(array_unique(array_map('intval', $orderIds)));
        if ($ids === []) {
            throw new ShiftTransferException('اختر طلبًا واحدًا على الأقل للنقل.');
        }

        $locked = Shift::query()->whereIn('id', [$sourceShift->getKey(), $targetShift->getKey()])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        /** @var Shift $source */
        $source = $locked->get($sourceShift->getKey()) ?? throw new ShiftTransferException('الوردية المصدر غير موجودة.');
        /** @var Shift $target */
        $target = $locked->get($targetShift->getKey()) ?? throw new ShiftTransferException('الوردية الهدف غير موجودة.');

        if (! $this->isClosed($source) || ! $this->isClosed($target)) {
            throw new ShiftTransferException('لا يمكن نقل الطلبات من أو إلى وردية مفتوحة. يُرجى إغلاقها أولًا.');
        }

        $orders = Order::query()->whereIn('id', $ids)->where('shift_id', $source->getKey())->orderBy('order_number')->orderBy('id')->get();
        if ($orders->count() !== count($ids)) {
            throw new ShiftTransferException('بعض الطلبات المحددة لا تتبع الوردية المصدر.');
        }

        if ($orders->contains(fn (Order $order): bool => ! in_array($order->status, [OrderStatus::COMPLETED, OrderStatus::CANCELLED], true))) {
            throw new ShiftTransferException('يمكن نقل الطلبات المكتملة أو الملغاة فقط.');
        }

        $ledger = new TransferLedger;
        $ledger->rememberShift($source);
        $ledger->rememberShift($target);
        $before = ['source' => $this->figures->of($source), 'target' => $this->figures->of($target)];

        $targetSessions = TerminalSession::query()->where('shift_id', $target->getKey())->orderBy('opened_at')->orderBy('id')->get();
        $terminalOf = DB::table('terminal_sessions')->where('shift_id', $source->getKey())->pluck('terminal_id', 'id');
        $sessionFor = function (?int $old, string $createdAt) use ($targetSessions, $terminalOf): ?int {
            if ($old === null) {
                return null;
            }

            $terminal = $terminalOf[$old] ?? null;
            $candidates = $targetSessions->when($terminal !== null, fn (Collection $all): Collection => $all->where('terminal_id', $terminal));
            $at = Carbon::parse($createdAt);

            return ($candidates->first(fn (TerminalSession $s): bool => $s->opened_at->lte($at) && ($s->closed_at === null || $s->closed_at->gte($at)))
                ?? $candidates->first()
                ?? $targetSessions->first())?->getKey();
        };

        $renumbered = $this->moveOrderRows($orders, $source, $target, $ledger);

        $externalIds = ExternalOrder::query()->whereIn('host_order_id', $ids)->pluck('id')->all();
        $affectedSessions = [];
        $moved = ['orders' => count($ids)];
        $scopes = [
            'payments' => fn ($query) => $query->whereIn('order_id', $ids),
            'order_returns' => fn ($query) => $query->whereIn('order_id', $ids),
            'external_order_collections' => fn ($query) => $query->whereIn('external_order_id', $externalIds),
        ];
        foreach ($scopes as $table => $scope) {
            $rows = $scope(DB::table($table)->where('shift_id', $source->getKey()))->get(['id', 'created_at', 'terminal_session_id']);
            foreach ($rows as $row) {
                $affectedSessions[] = $row->terminal_session_id;
            }
            $this->moveRows($table, $rows, $target->getKey(), $source->getKey(), $sessionFor, $ledger);
            $moved[$table] = $rows->count();
        }

        $this->moveAuditLogs(
            DB::table('audit_logs')
                ->where('shift_id', $source->getKey())
                ->where('auditable_type', (new Order)->getMorphClass())
                ->whereIn('auditable_id', $ids)
                ->get(['id', 'business_date']),
            $source->getKey(),
            $target->getKey(),
            $target->business_date?->toDateString(),
            $ledger,
        );
        $moved['audit_logs'] = count($ledger->toSnapshot()['rows']['audit_logs'] ?? []);

        $this->refreshSessionCash($affectedSessions, $ledger);

        $stock = ['status' => 'none'];
        $stockWarning = null;
        if ($source->business_date?->toDateString() !== $target->business_date?->toDateString()) {
            ['stock' => $stock, 'warning' => $stockWarning] = $this->stock->moveOrders($ids, $target->business_date?->toDateString(), $ledger);
        }

        foreach ([$source, $target] as $shift) {
            $end = $this->figures->expectedCash($shift);
            $real = $shift->real_cash !== null ? round((float) $shift->real_cash, 2) : $end;
            $difference = round($end - $real, 2);
            $shift->forceFill(['end_cash' => $end, 'real_cash' => $real, 'losses_amount' => $difference, 'has_deficit' => $difference > 0])->saveQuietly();
        }

        $after = ['source' => $this->figures->of($source->refresh()), 'target' => $this->figures->of($target->refresh())];

        $warnings = [];
        if ($renumbered !== []) {
            $warnings[] = count($renumbered).' من أرقام الطلبات مستخدمة في الوردية الهدف، فسيأخذ كل منها أول رقم متاح بعد آخر رقم فيها.';
        }
        $left = DB::table('payments')->whereIn('order_id', $ids)->where('shift_id', '!=', $source->getKey())->count();
        if ($left > 0) {
            $warnings[] = "{$left} دفعة لهذه الطلبات سُجّلت في ورديات أخرى، وتبقى فيها لأن النقدية تُحسب في الوردية التي استلمتها.";
        }

        if ($stockWarning !== null) {
            $warnings[] = $stockWarning;
        }

        foreach ([$source, $target] as $shift) {
            $details = ['orders_moved' => count($ids), 'source_shift_id' => $source->getKey(), 'target_shift_id' => $target->getKey()];
            $side = $shift->is($source) ? 'source' : 'target';
            $this->auditShift($shift, $before[$side], $after[$side], $reason, self::CONTEXT_MOVE, $details);
        }

        return [
            'snapshot' => $ledger->toSnapshot(),
            'preview' => new TransferPreview(ShiftTransfer::KIND_MOVE_ORDERS, $before, $after, $warnings, $renumbered, $moved, $stock),
        ];
    }

    /**
     * Move the orders. A number that the target shift already uses is replaced
     * by the next free one; the old number stays in the snapshot.
     *
     * @param  Collection<int, Order>  $orders
     * @return list<array{order_id: int, from: int, to: int}>
     */
    private function moveOrderRows(Collection $orders, Shift $source, Shift $target, TransferLedger $ledger): array
    {
        $taken = DB::table('orders')->where('shift_id', $target->getKey())->pluck('order_number')->filter(fn ($n): bool => $n !== null)->map(fn ($n): int => (int) $n);
        $used = array_fill_keys($taken->all(), true);
        $next = (int) $taken->max();

        $renumbered = [];
        $plain = [];
        foreach ($orders as $order) {
            $number = $order->order_number !== null ? (int) $order->order_number : null;

            if ($number === null || ! isset($used[$number])) {
                if ($number !== null) {
                    $used[$number] = true;
                }
                $plain[] = $order->getKey();
                $ledger->rememberRow('orders', $order->getKey(), ['shift_id' => $source->getKey()]);

                continue;
            }

            do {
                $next++;
            } while (isset($used[$next]));
            $used[$next] = true;

            $ledger->rememberRow('orders', $order->getKey(), ['shift_id' => $source->getKey(), 'order_number' => $number]);
            DB::table('orders')->where('id', $order->getKey())->update(['shift_id' => $target->getKey(), 'order_number' => $next]);
            $renumbered[] = ['order_id' => $order->getKey(), 'from' => $number, 'to' => $next];
        }

        foreach (array_chunk($plain, 500) as $chunk) {
            DB::table('orders')->whereIn('id', $chunk)->update(['shift_id' => $target->getKey()]);
        }

        return $renumbered;
    }

    /**
     * Recompute the expected cash recorded on the drawer sessions that gave or
     * took money rows.
     *
     * @param  list<int|null>  $oldSessionIds
     */
    private function refreshSessionCash(array $oldSessionIds, TransferLedger $ledger): void
    {
        $rows = $ledger->toSnapshot()['rows'];
        $newIds = collect(self::MONEY_TABLES)
            ->flatMap(fn (string $table) => DB::table($table)->whereIn('id', array_keys($rows[$table] ?? []))->pluck('terminal_session_id'))
            ->merge($oldSessionIds)
            ->filter()
            ->unique()
            ->values()
            ->all();

        TerminalSession::query()->whereIn('id', $newIds)->whereNotNull('closed_at')->get()->each(function (TerminalSession $session) use ($ledger): void {
            $ledger->rememberSession($session);
            $session->forceFill(['expected_cash' => $this->sessions->expectedCash($session)])->saveQuietly();
        });
    }

    // ------------------------------------------------------------------
    // Undo
    // ------------------------------------------------------------------

    /**
     * Put everything back as the snapshot says and delete the shift that a split
     * created. Refused when either shift changed after the operation.
     *
     * @throws ShiftTransferException
     */
    public function undo(ShiftTransfer $transfer, ?User $by = null, ?string $reason = null): ShiftTransfer
    {
        return DB::transaction(function () use ($transfer, $by, $reason): ShiftTransfer {
            /** @var ShiftTransfer $transfer */
            $transfer = ShiftTransfer::query()->lockForUpdate()->findOrFail($transfer->getKey());

            if ($transfer->isUndone()) {
                throw new ShiftTransferException('سبق التراجع عن هذه العملية.');
            }

            $shiftIds = [$transfer->source_shift_id, $transfer->target_shift_id];
            $shifts = Shift::query()->whereIn('id', $shiftIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $this->assertUndoable($transfer, $shifts);

            /** @var Shift $source */
            $source = $shifts->get($transfer->source_shift_id);
            $snapshot = $transfer->snapshot;
            $label = $transfer->kind === ShiftTransfer::KIND_SPLIT ? 'التقسيم' : 'النقل';

            $targetUuid = null;
            $targetDate = null;
            if ($transfer->created_shift) {
                $created = $shifts->get($transfer->target_shift_id);
                $targetUuid = $created?->uuid;
                $targetDate = $created?->business_date?->toDateString();
            }

            $before = $this->figures->of($source);

            foreach ($snapshot['sessions'] ?? [] as $id => $attributes) {
                DB::table('terminal_sessions')->where('id', $id)->update($attributes);
            }
            foreach ($snapshot['handovers'] ?? [] as $id => $sessionId) {
                DB::table('terminal_session_handovers')->where('id', $id)->update(['terminal_session_id' => $sessionId]);
            }
            foreach ($snapshot['rows'] ?? [] as $table => $rows) {
                $this->restoreRows($table, $rows);
            }
            foreach ($snapshot['created_rows'] ?? [] as $table => $ids) {
                foreach (array_chunk($ids, 500) as $chunk) {
                    DB::table($table)->whereIn('id', $chunk)->delete();
                }
            }
            foreach ($snapshot['shifts'] ?? [] as $id => $attributes) {
                DB::table('shifts')->where('id', $id)->update($attributes);
            }

            if ($transfer->created_shift) {
                DB::table('terminal_sessions')->whereIn('id', $snapshot['created_sessions'] ?? [])->delete();

                foreach (['orders', ...self::MONEY_TABLES, 'terminal_sessions', 'held_sales'] as $table) {
                    if (DB::table($table)->where('shift_id', $transfer->target_shift_id)->exists()) {
                        throw new ShiftTransferException("لا يمكن التراجع عن {$label} لأن الوردية الجديدة ما زالت تحتوي بيانات.");
                    }
                }

                DB::table('shifts')->where('id', $transfer->target_shift_id)->delete();
            }

            app(TerminalSessionResolver::class)->flush();

            $transfer->forceFill(['undone_at' => now(), 'undone_by' => ($by ?? Auth::user())?->getKey()])->save();

            $source->refresh();
            $this->auditShift($source, $before, $this->figures->of($source), $reason, $transfer->kind === ShiftTransfer::KIND_SPLIT ? self::CONTEXT_SPLIT : self::CONTEXT_MOVE, [
                'undo_of' => $transfer->getKey(),
            ]);

            $existing = array_filter($shiftIds, fn ($id): bool => (int) $id !== (int) $transfer->target_shift_id || ! $transfer->created_shift);
            $this->queueSync($snapshot, $existing, [$targetDate], $targetUuid);

            return $transfer;
        });
    }

    /**
     * @param  Collection<int, Shift>  $shifts
     *
     * @throws ShiftTransferException
     */
    private function assertUndoable(ShiftTransfer $transfer, Collection $shifts): void
    {
        $label = $transfer->kind === ShiftTransfer::KIND_SPLIT ? 'التقسيم' : 'النقل';
        $ids = [$transfer->source_shift_id, $transfer->target_shift_id];

        if ($shifts->count() !== 2) {
            throw new ShiftTransferException("لا يمكن التراجع عن {$label} لأن إحدى الورديتين لم تعد موجودة.");
        }

        $laterTransfer = ShiftTransfer::query()
            ->where('id', '>', $transfer->getKey())
            ->whereNull('undone_at')
            ->where(fn ($query) => $query->whereIn('source_shift_id', $ids)->orWhereIn('target_shift_id', $ids))
            ->exists();
        if ($laterTransfer) {
            throw new ShiftTransferException('لا يمكن التراجع قبل التراجع عن عملية لاحقة على إحدى الورديتين.');
        }

        $edited = $shifts->contains(fn (Shift $shift): bool => ($shift->money_edited_at !== null && $shift->money_edited_at->gt($transfer->created_at))
            || ($shift->updated_at !== null && $shift->updated_at->gt($transfer->created_at)));
        if ($edited) {
            throw new ShiftTransferException("لا يمكن التراجع لأن إحدى الورديتين عُدّلت بعد {$label}.");
        }

        $this->assertStockUntouched($transfer, $label);

        foreach (self::UNDO_GUARD_TABLES as $table) {
            $changed = DB::table($table)->whereIn('shift_id', $ids)->where('created_at', '>', $transfer->created_at->format('Y-m-d H:i:s'))->exists();
            if ($changed) {
                throw new ShiftTransferException("لا يمكن التراجع لأن إحدى الورديتين عُدّلت بعد {$label}.");
            }
        }
    }

    /**
     * The stock days must still be as the operation left them: no daily row it
     * changed or created has moved on since, and no movement was recorded on a
     * day it created (undo deletes that day).
     *
     * @throws ShiftTransferException
     */
    private function assertStockUntouched(ShiftTransfer $transfer, string $label): void
    {
        $snapshot = $transfer->snapshot;
        $since = $transfer->created_at->format('Y-m-d H:i:s');
        $created = array_map('intval', $snapshot['created_rows'][StockDayRebuilder::TABLE] ?? []);
        $daily = [...$created, ...array_map('intval', array_keys($snapshot['rows'][StockDayRebuilder::TABLE] ?? []))];

        foreach (array_chunk($daily, 500) as $chunk) {
            if (DB::table(StockDayRebuilder::TABLE)->whereIn('id', $chunk)->where('updated_at', '>', $since)->exists()) {
                throw new ShiftTransferException("لا يمكن التراجع عن {$label} لأن سجلات المخزون اليومية تغيّرت بعده.");
            }
        }

        $dates = $created === [] ? [] : DB::table(StockDayRebuilder::TABLE)->whereIn('id', $created)->pluck('date')->map(fn ($date): string => substr((string) $date, 0, 10))->unique()->all();
        foreach ($dates as $date) {
            if (DB::table('inventory_item_movements')->whereDate('business_date', $date)->where('created_at', '>', $since)->exists()) {
                throw new ShiftTransferException("لا يمكن التراجع عن {$label} لأن حركات مخزون جديدة سُجّلت بعده في يوم المخزون الجديد.");
            }
        }
    }

    /**
     * @param  array<int|string, array<string, mixed>>  $rows  id => previous column values
     */
    private function restoreRows(string $table, array $rows): void
    {
        $groups = [];
        foreach ($rows as $id => $previous) {
            $groups[json_encode($previous, JSON_THROW_ON_ERROR)][] = (int) $id;
        }

        foreach ($groups as $json => $ids) {
            /** @var array<string, mixed> $previous */
            $previous = json_decode((string) $json, true, 512, JSON_THROW_ON_ERROR);
            foreach (array_chunk($ids, 500) as $chunk) {
                DB::table($table)->whereIn('id', $chunk)->update($previous);
            }
        }
    }

    // ------------------------------------------------------------------
    // Shared
    // ------------------------------------------------------------------

    /**
     * Move rows to another shift (and, for money rows, to the drawer session the
     * mapper picks), remembering where each came from.
     *
     * @param  Collection<int, \stdClass>  $rows
     * @param  (Closure(?int, string): ?int)|null  $sessionFor
     */
    private function moveRows(string $table, Collection $rows, int $toShift, int $fromShift, ?Closure $sessionFor, TransferLedger $ledger): void
    {
        if ($rows->isEmpty()) {
            return;
        }

        if ($sessionFor === null) {
            foreach ($rows as $row) {
                $ledger->rememberRow($table, (int) $row->id, ['shift_id' => $fromShift]);
            }
            foreach ($rows->pluck('id')->chunk(500) as $chunk) {
                DB::table($table)->whereIn('id', $chunk->all())->update(['shift_id' => $toShift]);
            }

            return;
        }

        $groups = [];
        foreach ($rows as $row) {
            $old = $row->terminal_session_id !== null ? (int) $row->terminal_session_id : null;
            $new = $sessionFor($old, (string) ($row->created_at ?? now()->toDateTimeString()));
            $ledger->rememberRow($table, (int) $row->id, ['shift_id' => $fromShift, 'terminal_session_id' => $old]);
            $groups[$new ?? 0][] = (int) $row->id;
        }

        foreach ($groups as $session => $ids) {
            foreach (array_chunk($ids, 500) as $chunk) {
                DB::table($table)->whereIn('id', $chunk)->update(['shift_id' => $toShift, 'terminal_session_id' => $session ?: null]);
            }
        }
    }

    /**
     * Audit rows follow the shift they moved to; they are append-only models,
     * so they move with a plain query.
     *
     * @param  Collection<int, \stdClass>  $rows
     */
    private function moveAuditLogs(Collection $rows, int $fromShift, int $toShift, ?string $businessDate, TransferLedger $ledger): void
    {
        foreach ($rows as $row) {
            $ledger->rememberRow('audit_logs', (int) $row->id, ['shift_id' => $fromShift, 'business_date' => $row->business_date]);
        }

        foreach ($rows->pluck('id')->chunk(500) as $chunk) {
            DB::table('audit_logs')->whereIn('id', $chunk->all())->update(['shift_id' => $toShift, 'business_date' => $businessDate]);
        }
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @param  array<string, mixed>  $details
     */
    private function auditShift(Shift $shift, array $before, array $after, ?string $reason, string $context, array $details): void
    {
        $keys = ['start_cash', 'expected_cash', 'real_cash', 'losses', 'orders_count', 'sales'];

        AuditLogger::record(
            $shift,
            AuditAction::UPDATED,
            array_intersect_key($before, array_flip($keys)),
            array_intersect_key($after, array_flip($keys)) + $details,
            $reason,
            $context,
            $shift,
        );
    }

    /**
     * Run an operation and roll everything back, handing out what it computed.
     *
     * @template T of array<string, mixed>
     *
     * @param  Closure(): T  $operation
     * @return T
     */
    private function dryRun(Closure $operation): array
    {
        $result = null;

        try {
            DB::transaction(function () use ($operation, &$result): void {
                $result = $operation();

                throw new DryRunRollback;
            });
        } catch (DryRunRollback) {
            // Rolled back on purpose.
        }

        return $result;
    }

    private function isClosed(Shift $shift): bool
    {
        return (bool) $shift->closed && $shift->end_at !== null;
    }

    private function requireReason(string $reason): string
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw new ShiftTransferException('سبب العملية مطلوب.');
        }

        return $reason;
    }

    /**
     * Queue every changed document for the platform. Bulk updates skip the sync
     * observer, so this lists them from the snapshot (current rows, so it works
     * for the operation and for its undo alike).
     *
     * @param  array<string, mixed>  $snapshot
     * @param  list<int>  $shiftIds  shifts that exist after the operation
     * @param  list<string|null>  $extraDates
     */
    private function queueSync(array $snapshot, array $shiftIds, array $extraDates, ?string $deletedShiftUuid = null): void
    {
        if (PlatformConnection::active() === null) {
            return;
        }

        $rows = $snapshot['rows'] ?? [];
        $ids = fn (string $table): array => array_map('intval', array_keys($rows[$table] ?? []));

        $orderIds = $ids('orders');
        foreach (array_chunk($ids('payments'), 500) as $chunk) {
            $orderIds = array_merge($orderIds, Payment::query()->whereIn('id', $chunk)->pluck('order_id')->all());
        }
        foreach (array_chunk($ids('order_returns'), 500) as $chunk) {
            $orderIds = array_merge($orderIds, OrderReturn::query()->whereIn('id', $chunk)->whereNotNull('order_id')->pluck('order_id')->all());
        }
        foreach (array_chunk($ids('external_order_collections'), 500) as $chunk) {
            $orderIds = array_merge($orderIds, DB::table('external_order_collections')
                ->join('external_orders', 'external_orders.id', '=', 'external_order_collections.external_order_id')
                ->whereIn('external_order_collections.id', $chunk)
                ->pluck('external_orders.host_order_id')->all());
        }

        $documents = [
            [DocumentType::Order, fn (array $chunk) => Order::query()->whereIn('id', $chunk)->whereIn('status', [OrderStatus::COMPLETED->value, OrderStatus::CANCELLED->value]), array_values(array_unique($orderIds))],
            [DocumentType::OrderReturn, fn (array $chunk) => OrderReturn::query()->whereIn('id', $chunk), $ids('order_returns')],
            [DocumentType::Expense, fn (array $chunk) => Expense::query()->whereIn('id', $chunk), $ids('expenses')],
            [DocumentType::Revenue, fn (array $chunk) => Revenue::query()->whereIn('id', $chunk), $ids('revenues')],
            [DocumentType::AuditLog, fn (array $chunk) => AuditLog::query()->whereIn('id', $chunk), $ids('audit_logs')],
        ];

        foreach ($documents as [$type, $query, $all]) {
            foreach (array_chunk($all, 500) as $chunk) {
                foreach ($query($chunk)->pluck('uuid') as $uuid) {
                    Outbox::record($type, (string) $uuid);
                }
            }
        }

        foreach (Shift::query()->whereIn('id', $shiftIds)->get(['id', 'uuid', 'business_date']) as $shift) {
            Outbox::record(DocumentType::Shift, (string) $shift->uuid);
            $extraDates[] = $shift->business_date?->toDateString();
        }

        if ($deletedShiftUuid !== null) {
            Outbox::record(DocumentType::Shift, $deletedShiftUuid, 'delete');
        }

        $stockDocuments = [
            'purchase_invoices' => DocumentType::PurchaseInvoice,
            'return_purchase_invoices' => DocumentType::PurchaseReturn,
            'wastes' => DocumentType::Waste,
            'stocktakings' => DocumentType::Stocktaking,
        ];
        foreach ($stockDocuments as $table => $type) {
            foreach (array_chunk($ids($table), 500) as $chunk) {
                // Like the observer: only closed documents are sent.
                foreach (DB::table($table)->whereIn('id', $chunk)->whereNotNull('closed_at')->whereNotNull('uuid')->pluck('uuid') as $uuid) {
                    Outbox::record($type, (string) $uuid);
                }
            }
        }

        foreach ($snapshot['stock_dates'] ?? [] as $date) {
            Outbox::record(DocumentType::InventoryDay, DateDocument::uuid(DocumentType::InventoryDay, $date), key: $date);
        }

        foreach (array_unique(array_filter([...($snapshot['dates'] ?? []), ...$extraDates])) as $date) {
            Outbox::record(DocumentType::DaySummary, DateDocument::uuid(DocumentType::DaySummary, $date), key: $date);
        }
    }
}
