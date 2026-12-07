<?php

use App\Enums\SettingKey;
use App\Models\AuditLog;
use App\Models\Expense;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Revenue;
use App\Models\Shift;
use App\Models\ShiftTransfer;
use App\Models\SyncOutbox;
use App\Models\Terminal;
use App\Models\TerminalSession;
use App\Models\TerminalSessionHandover;
use App\Models\User;
use App\Services\SettingsService;
use App\Services\ShiftTransfer\ShiftFigures;
use App\Services\ShiftTransfer\ShiftTransferException;
use App\Services\ShiftTransfer\ShiftTransferService;
use App\Sync\DocumentType;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/ShiftTransferFixtures.php';

beforeEach(function () {
    $this->vendor = User::factory()->vendor()->create();
    $this->actingAs($this->vendor);
    $this->service = app(ShiftTransferService::class);
    $this->cut = Carbon::parse('2026-12-02 02:00:00', config('app.timezone'));
});

it('splits a two day shift and keeps every total', function () {
    $f = twoDayShift();
    $before = DB::table('shifts')->where('id', $f['shift']->id)->first();

    $transfer = $this->service->split($f['shift'], $this->cut, 'الكاشير نسي الإغلاق');

    $source = Shift::query()->findOrFail($f['shift']->id);
    $target = Shift::query()->findOrFail($transfer->target_shift_id);

    // Who owns what
    expect($transfer->kind)->toBe('split')->and($transfer->created_shift)->toBeTrue()
        ->and(Order::query()->where('shift_id', $source->id)->pluck('order_number')->map(fn ($n) => (int) $n)->sort()->values()->all())->toBe([1, 2, 3])
        ->and(Order::query()->where('shift_id', $target->id)->pluck('order_number')->map(fn ($n) => (int) $n)->all())->toBe([4])
        ->and(Payment::query()->where('shift_id', $source->id)->pluck('amount')->map(fn ($a) => (float) $a)->sort()->values()->all())->toBe([60.0, 80.0, 100.0])
        ->and(Payment::query()->where('shift_id', $target->id)->pluck('amount')->map(fn ($a) => (float) $a)->sort()->values()->all())->toBe([50.0])
        ->and(Expense::query()->where('shift_id', $source->id)->sum('amount'))->toEqual(10)
        ->and(Expense::query()->where('shift_id', $target->id)->sum('amount'))->toEqual(15)
        ->and(Revenue::query()->where('shift_id', $source->id)->sum('amount'))->toEqual(20)
        ->and(Revenue::query()->where('shift_id', $target->id)->sum('amount'))->toEqual(30)
        ->and(DB::table('order_returns')->where('shift_id', $target->id)->sum('total_refund'))->toEqual(25)
        ->and(AuditLog::query()->where('shift_id', $target->id)->where('context', 'test')->count())->toBe(1)
        ->and($target->user_id)->toBe($f['second']->id)
        ->and($target->business_date->toDateString())->toBe('2026-12-02')
        ->and($target->start_at->toDateTimeString())->toBe('2026-12-02 02:00:00')
        ->and($target->end_at->toDateTimeString())->toBe('2026-12-02 22:00:00')
        ->and($target->closed)->toBeTrue();

    // Cash: the first shift closes balanced, the second inherits the drawer and the real shortage
    expect((float) $source->end_cash)->toBe(290.0)
        ->and((float) $source->real_cash)->toBe(290.0)
        ->and((float) $source->losses_amount)->toBe(0.0)
        ->and($source->has_deficit)->toBeFalse()
        ->and($source->end_at->toDateTimeString())->toBe('2026-12-02 02:00:00')
        ->and((float) $source->start_cash)->toBe(100.0)
        ->and((float) $target->start_cash)->toBe(290.0)
        ->and((float) $target->end_cash)->toBe((float) $before->end_cash)
        ->and((float) $target->real_cash)->toBe((float) $before->real_cash)
        ->and((float) $target->losses_amount)->toBe(20.0)
        ->and($target->has_deficit)->toBeTrue();

    // Drawer sessions: the old one closes at the cut, the twin carries on
    $old = TerminalSession::query()->findOrFail($f['session']->id);
    $twin = TerminalSession::query()->where('shift_id', $target->id)->sole();
    expect($old->closed_at->toDateTimeString())->toBe('2026-12-02 02:00:00')
        ->and((float) $old->expected_cash)->toBe(290.0)
        ->and($twin->terminal_id)->toBe($old->terminal_id)
        ->and((float) $twin->opening_cash)->toBe(290.0)
        ->and($twin->opened_at->toDateTimeString())->toBe('2026-12-02 02:00:00')
        ->and($twin->closed_at->toDateTimeString())->toBe('2026-12-02 22:00:00')
        ->and((float) $twin->expected_cash)->toBe((float) $before->end_cash)
        ->and(Payment::query()->where('shift_id', $target->id)->pluck('terminal_session_id')->unique()->all())->toBe([$twin->id])
        ->and(Payment::query()->where('shift_id', $source->id)->pluck('terminal_session_id')->unique()->all())->toBe([$old->id]);

    // Audit trail
    expect(AuditLog::query()->where('context', 'shift_split')->where('shift_id', $source->id)->where('reason', 'الكاشير نسي الإغلاق')->count())->toBe(1);
});

it('keeps an order opened before the cut together with its payment taken after it', function () {
    $f = twoDayShift();

    $preview = $this->service->previewSplit($f['shift'], $this->cut);

    // Order #3 was opened 23:50 and paid next morning (its payment stays with it); the refund of order #1 came after the cut
    expect($preview->warnings)->toHaveCount(3)
        ->and($preview->warnings[0])->toContain('1 طلبًا')->toContain('تبقى دفعته معه في الوردية الأولى')
        ->and($preview->warnings[1])->toContain('1 مرتجعًا')
        ->and($preview->warnings[2])->toContain('سيبقى تاريخ المخزون دون تغيير');

    $this->service->split($f['shift'], $this->cut, 'سبب');

    expect(Order::query()->findOrFail($f['o3']->id)->shift_id)->toBe($f['shift']->id)
        ->and(Payment::query()->findOrFail($f['p3']->id)->shift_id)->toBe($f['shift']->id)
        ->and(Payment::query()->findOrFail($f['p3']->id)->terminal_session_id)->toBe($f['session']->id)
        ->and(DB::table('order_returns')->where('id', $f['return']->id)->value('shift_id'))->not->toBe($f['shift']->id);
});

it('shows the same figures in the preview as the execution produces, and changes nothing', function () {
    $f = twoDayShift();
    $state = transferState();
    $outbox = SyncOutbox::query()->count();

    $preview = $this->service->previewSplit($f['shift'], $this->cut);

    expect(transferState())->toBe($state)
        ->and(Shift::query()->count())->toBe(1)
        ->and(SyncOutbox::query()->count())->toBe($outbox);

    $transfer = $this->service->split($f['shift'], $this->cut, 'سبب');
    $target = Shift::query()->findOrFail($transfer->target_shift_id);
    $source = Shift::query()->findOrFail($f['shift']->id);

    expect($preview->after['target']['orders_count'])->toBe(1)
        ->and($preview->after['source']['expected_cash'])->toBe((float) $source->end_cash)
        ->and($preview->after['target']['expected_cash'])->toBe((float) $target->end_cash)
        ->and($preview->after['target']['payments'])->toBe(['cash' => 50.0])
        ->and($preview->before['source']['expected_cash'])->toBe(300.0)
        ->and($preview->before['target'])->toBeNull();
});

it('keeps sales, payments, expenses, revenues and refunds equal across the two shifts', function () {
    $f = twoDayShift();
    $figures = app(ShiftFigures::class);
    $whole = $figures->of($f['shift']);

    $transfer = $this->service->split($f['shift'], $this->cut, 'سبب');

    $a = $figures->of(Shift::query()->findOrFail($f['shift']->id));
    $b = $figures->of(Shift::query()->findOrFail($transfer->target_shift_id));

    expect($a['orders_count'] + $b['orders_count'])->toBe($whole['orders_count'])
        ->and(round($a['sales'] + $b['sales'], 2))->toBe($whole['sales'])
        ->and(round($a['payments']['cash'] + $b['payments']['cash'], 2))->toBe($whole['payments']['cash'])
        ->and(round($a['payments']['card'] + ($b['payments']['card'] ?? 0), 2))->toBe($whole['payments']['card'])
        ->and(round($a['expenses'] + $b['expenses'], 2))->toBe($whole['expenses'])
        ->and(round($a['revenues'] + $b['revenues'], 2))->toBe($whole['revenues'])
        ->and(round($a['refunds'] + $b['refunds'], 2))->toBe($whole['refunds'])
        ->and($b['expected_cash'])->toBe($whole['expected_cash']);
});

it('suggests the middle of the longest pause between orders', function () {
    $f = twoDayShift();

    // Longest gap: 12-01 23:50 -> 12-02 08:30, middle 04:10
    expect($this->service->suggestCut($f['shift'])->toDateTimeString())->toBe('2026-12-02 04:10:00');
});

it('refuses an open shift, a cut outside the shift, and a missing reason', function () {
    $f = twoDayShift();

    $open = Shift::query()->create(['user_id' => $f['cashier']->id, 'start_at' => '2026-12-03 09:00:00', 'start_cash' => 0, 'closed' => false]);
    expect(fn () => $this->service->split($open, Carbon::parse('2026-12-03 10:00:00'), 'سبب'))
        ->toThrow(ShiftTransferException::class, 'لا يمكن تقسيم وردية مفتوحة. يُرجى إغلاقها أولًا.');

    foreach (['2026-12-01 10:00:00', '2026-12-01 09:00:00', '2026-12-02 22:00:00', '2026-12-05 00:00:00'] as $time) {
        expect(fn () => $this->service->previewSplit($f['shift'], Carbon::parse($time)))->toThrow(ShiftTransferException::class, 'وقت القطع');
    }

    expect(fn () => $this->service->split($f['shift'], $this->cut, '   '))->toThrow(ShiftTransferException::class, 'سبب');
    expect(ShiftTransfer::query()->count())->toBe(0)->and(Shift::query()->count())->toBe(2);
});

it('splits the drawers of two sales points across the cut', function () {
    app(SettingsService::class)->set(SettingKey::FEATURE_MULTI_TERMINAL_ENABLED->value, true);
    app(SettingsService::class)->set(SettingKey::MAX_TERMINALS->value, '3');

    $front = Terminal::query()->create(['name' => 'كاشير ١']);
    $back = Terminal::query()->create(['name' => 'كاشير ٢']);
    $f = twoDayShift($front);

    // A second drawer opened after the cut with 50 in it, one cash sale and one expense there
    $lateCashier = User::factory()->cashier()->create();
    $late = TerminalSession::query()->create([
        'shift_id' => $f['shift']->id, 'terminal_id' => $back->id, 'user_id' => $lateCashier->id, 'opened_by' => $lateCashier->id,
        'closed_by' => $lateCashier->id, 'opening_cash' => 50, 'opened_at' => '2026-12-02 09:00:00', 'closed_at' => '2026-12-02 20:00:00',
    ]);
    $o5 = Order::factory()->create(['shift_id' => $f['shift']->id, 'user_id' => $lateCashier->id, 'terminal_id' => $back->id, 'status' => 'completed', 'order_number' => 5, 'total' => 40, 'sub_total' => 40]);
    stampAt('orders', $o5->id, '2026-12-02 10:00:00');
    $p5 = Payment::query()->create(['order_id' => $o5->id, 'amount' => 40, 'method' => 'cash', 'shift_id' => $f['shift']->id, 'terminal_session_id' => $late->id]);
    stampAt('payments', $p5->id, '2026-12-02 10:00:00');
    DB::table('shifts')->where('id', $f['shift']->id)->update(['start_cash' => 150]);

    // Cashiers hand the first drawer over before and after the cut
    $before = TerminalSessionHandover::query()->create(['terminal_session_id' => $f['session']->id, 'from_user_id' => $f['cashier']->id, 'to_user_id' => $f['second']->id, 'handed_at' => '2026-12-01 18:00:00']);
    $after = TerminalSessionHandover::query()->create(['terminal_session_id' => $f['session']->id, 'from_user_id' => $f['second']->id, 'to_user_id' => $lateCashier->id, 'handed_at' => '2026-12-02 12:00:00']);
    $f['session']->forceFill(['user_id' => $lateCashier->id])->saveQuietly();
    $original = closeFigures($f['shift']->refresh(), realShortage: 20);

    $transfer = $this->service->split($f['shift'], $this->cut, 'سبب');
    $source = Shift::query()->findOrFail($f['shift']->id);
    $target = Shift::query()->findOrFail($transfer->target_shift_id);

    $twin = TerminalSession::query()->where('shift_id', $target->id)->where('terminal_id', $front->id)->sole();
    $old = TerminalSession::query()->findOrFail($f['session']->id);

    expect(TerminalSession::query()->findOrFail($late->id)->shift_id)->toBe($target->id)
        ->and(Payment::query()->findOrFail($p5->id)->terminal_session_id)->toBe($late->id)
        // the late drawer's opening cash left the first shift and joined the second
        ->and((float) $source->start_cash)->toBe(100.0)
        ->and((float) $source->end_cash)->toBe(290.0)
        ->and((float) $target->start_cash)->toBe(340.0)
        // nothing was created or lost in total
        ->and((float) $target->end_cash)->toBe((float) $original->end_cash)
        ->and((float) $twin->opening_cash)->toBe(290.0)
        ->and($twin->user_id)->toBe($lateCashier->id)
        ->and($old->user_id)->toBe($f['second']->id)
        ->and(TerminalSessionHandover::query()->findOrFail($before->id)->terminal_session_id)->toBe($old->id)
        ->and(TerminalSessionHandover::query()->findOrFail($after->id)->terminal_session_id)->toBe($twin->id)
        ->and(Order::query()->findOrFail($o5->id)->shift_id)->toBe($target->id)
        ->and(TerminalSession::query()->where('shift_id', $target->id)->count())->toBe(2)
        // the sum of the drawers is the shift
        ->and((float) TerminalSession::query()->where('shift_id', $target->id)->sum('expected_cash'))->toBe((float) $target->end_cash);

    // And the undo gives the original back, handovers and opening cash included
    $state = null;
    $this->service->undo($transfer, $this->vendor);
    expect((float) Shift::query()->findOrFail($f['shift']->id)->start_cash)->toBe(150.0)
        ->and(TerminalSessionHandover::query()->findOrFail($after->id)->terminal_session_id)->toBe($old->id)
        ->and(TerminalSession::query()->findOrFail($f['session']->id)->user_id)->toBe($lateCashier->id);
});

it('queues every changed document for the platform when paired', function () {
    $f = twoDayShift();
    pairPlatform();
    SyncOutbox::query()->delete();

    $transfer = $this->service->split($f['shift'], $this->cut, 'سبب');
    $target = Shift::query()->findOrFail($transfer->target_shift_id);
    $queued = fn (DocumentType $type, string $uuid, string $op = 'upsert'): bool => SyncOutbox::query()
        ->where('doc_type', $type->value)->where('doc_uuid', $uuid)->where('op', $op)->exists();

    expect($queued(DocumentType::Shift, $target->uuid))->toBeTrue()
        ->and($queued(DocumentType::Shift, $f['shift']->uuid))->toBeTrue()
        // moved orders; order #3 stays with its payment
        ->and($queued(DocumentType::Order, $f['o4']->uuid))->toBeTrue()
        ->and($queued(DocumentType::Order, $f['o3']->uuid))->toBeFalse()
        // the order of the moved refund
        ->and($queued(DocumentType::Order, $f['o1']->uuid))->toBeTrue()
        ->and($queued(DocumentType::Order, $f['o2']->uuid))->toBeFalse()
        ->and($queued(DocumentType::OrderReturn, $f['return']->uuid))->toBeTrue()
        ->and($queued(DocumentType::Expense, $f['e2']->uuid))->toBeTrue()
        ->and($queued(DocumentType::Expense, $f['e1']->uuid))->toBeFalse()
        ->and($queued(DocumentType::Revenue, $f['r2']->uuid))->toBeTrue()
        ->and($queued(DocumentType::AuditLog, $f['audits'][1]->uuid))->toBeTrue()
        ->and($queued(DocumentType::AuditLog, $f['audits'][0]->uuid))->toBeFalse()
        ->and(SyncOutbox::query()->where('doc_type', DocumentType::DaySummary->value)->pluck('doc_key')->unique()->sort()->values()->all())->toBe(['2026-12-01', '2026-12-02']);
});

it('does not queue anything when the install is not paired', function () {
    $f = twoDayShift();

    $this->service->split($f['shift'], $this->cut, 'سبب');

    expect(SyncOutbox::query()->count())->toBe(0);
});

it('undoes a split and restores the exact previous state', function () {
    $f = twoDayShift();
    $state = transferState();
    pairPlatform();
    SyncOutbox::query()->delete();

    $transfer = $this->service->split($f['shift'], $this->cut, 'سبب');
    $newUuid = Shift::query()->findOrFail($transfer->target_shift_id)->uuid;
    SyncOutbox::query()->delete();

    $this->service->undo($transfer, $this->vendor);

    expect(transferState())->toBe($state)
        ->and(Shift::query()->whereKey($transfer->target_shift_id)->exists())->toBeFalse()
        ->and($transfer->fresh()->undone_at)->not->toBeNull()
        ->and($transfer->fresh()->undone_by)->toBe($this->vendor->id)
        ->and(SyncOutbox::query()->where('doc_type', 'shift')->where('doc_uuid', $newUuid)->where('op', 'delete')->exists())->toBeTrue()
        ->and(SyncOutbox::query()->where('doc_type', 'shift')->where('doc_uuid', $f['shift']->uuid)->where('op', 'upsert')->exists())->toBeTrue()
        ->and(SyncOutbox::query()->where('doc_type', 'order')->where('doc_uuid', $f['o4']->uuid)->exists())->toBeTrue();

    expect(fn () => $this->service->undo($transfer, $this->vendor))->toThrow(ShiftTransferException::class, 'سبق التراجع');
});

it('refuses to undo after a shift changed', function () {
    $f = twoDayShift();
    $transfer = $this->service->split($f['shift'], $this->cut, 'سبب');

    $this->travel(1)->hours();
    DB::table('shifts')->where('id', $f['shift']->id)->update(['money_edited_at' => now()]);

    expect(fn () => $this->service->undo($transfer, $this->vendor))
        ->toThrow(ShiftTransferException::class, 'لا يمكن التراجع لأن إحدى الورديتين عُدّلت بعد التقسيم.');
    expect(Shift::query()->whereKey($transfer->target_shift_id)->exists())->toBeTrue();
});

it('refuses to undo when a row was added to the new shift afterwards', function () {
    $f = twoDayShift();
    $transfer = $this->service->split($f['shift'], $this->cut, 'سبب');

    $this->travel(1)->hours();
    Expense::query()->create(['shift_id' => $transfer->target_shift_id, 'expence_type_id' => $f['e1']->expence_type_id, 'amount' => 5]);

    expect(fn () => $this->service->undo($transfer, $this->vendor))->toThrow(ShiftTransferException::class, 'عُدّلت بعد التقسيم');
});

it('refuses to undo while a later operation on the same shifts stands', function () {
    $f = twoDayShift();
    $first = $this->service->split($f['shift'], $this->cut, 'سبب');

    $this->travel(1)->hours();
    $second = $this->service->split(Shift::query()->findOrFail($first->target_shift_id), Carbon::parse('2026-12-02 12:00:00'), 'سبب آخر');

    expect(fn () => $this->service->undo($first, $this->vendor))->toThrow(ShiftTransferException::class, 'عملية لاحقة');

    $this->service->undo($second, $this->vendor);
    $this->service->undo($first->fresh(), $this->vendor);

    expect(Shift::query()->count())->toBe(1);
});

it('keeps every payment with its order and moves a deferred collection of an older order by time', function () {
    $f = twoDayShift();
    $figures = app(ShiftFigures::class);
    // An order of an earlier shift collected deferred after the cut, and one collected before it
    $earlier = Shift::query()->create(['user_id' => $f['cashier']->id, 'start_at' => '2026-11-30 10:00:00', 'end_at' => '2026-11-30 20:00:00', 'business_date' => '2026-11-30', 'start_cash' => 0, 'closed' => true]);
    $old = Order::factory()->create(['shift_id' => $earlier->id, 'user_id' => $f['cashier']->id, 'terminal_id' => $f['terminal']->id, 'status' => 'completed', 'order_number' => 90, 'total' => 70, 'sub_total' => 70]);
    stampAt('orders', $old->id, '2026-11-30 12:00:00');
    $late = Payment::query()->create(['order_id' => $old->id, 'amount' => 30, 'method' => 'cash', 'shift_id' => $f['shift']->id, 'terminal_session_id' => $f['session']->id]);
    stampAt('payments', $late->id, '2026-12-02 09:30:00');
    $early = Payment::query()->create(['order_id' => $old->id, 'amount' => 40, 'method' => 'cash', 'shift_id' => $f['shift']->id, 'terminal_session_id' => $f['session']->id]);
    stampAt('payments', $early->id, '2026-12-01 15:00:00');
    $whole = $figures->of($f['shift']->refresh());
    $state = transferState();

    $transfer = $this->service->split($f['shift']->refresh(), $this->cut, 'سبب');
    $source = Shift::query()->findOrFail($f['shift']->id);
    $target = Shift::query()->findOrFail($transfer->target_shift_id);

    $twin = TerminalSession::query()->where('shift_id', $target->id)->sole();

    // Every payment of an order of this shift sits in its order's shift
    foreach (Payment::query()->whereIn('order_id', [$f['o1']->id, $f['o2']->id, $f['o3']->id, $f['o4']->id])->get() as $payment) {
        expect($payment->shift_id)->toBe(Order::query()->findOrFail($payment->order_id)->shift_id);
    }

    // The deferred collection moves by its own time
    expect(Payment::query()->findOrFail($late->id)->shift_id)->toBe($target->id)
        ->and(Payment::query()->findOrFail($late->id)->terminal_session_id)->toBe($twin->id)
        ->and(Payment::query()->findOrFail($early->id)->shift_id)->toBe($source->id)
        ->and(Payment::query()->findOrFail($early->id)->terminal_session_id)->toBe($f['session']->id)
        // the old drawer keeps the payments that stayed in it
        ->and((float) TerminalSession::query()->findOrFail($f['session']->id)->expected_cash)->toBe((float) $source->end_cash)
        ->and((float) $twin->expected_cash)->toBe((float) $target->end_cash);

    // Totals before == after
    $a = $figures->of($source->refresh());
    $b = $figures->of($target->refresh());
    expect(round($a['payments']['cash'] + $b['payments']['cash'], 2))->toBe($whole['payments']['cash'])
        ->and((float) $target->end_cash)->toBe((float) $whole['expected_cash']);

    $this->service->undo($transfer, $this->vendor);
    expect(transferState())->toBe($state);
});
