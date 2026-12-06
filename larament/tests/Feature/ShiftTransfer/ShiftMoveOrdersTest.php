<?php

use App\Enums\OrderStatus;
use App\Enums\SettingKey;
use App\Models\AuditLog;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Shift;
use App\Models\ShiftTransfer;
use App\Models\SyncOutbox;
use App\Models\Terminal;
use App\Models\User;
use App\Services\SettingsService;
use App\Services\ShiftTransfer\ShiftTransferException;
use App\Services\ShiftTransfer\ShiftTransferService;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/ShiftTransferFixtures.php';

beforeEach(function () {
    $this->vendor = User::factory()->vendor()->create();
    $this->actingAs($this->vendor);
    $this->service = app(ShiftTransferService::class);
});

it('moves orders with their payments, returns and audit rows, renumbering on conflict', function () {
    $f = twoDayShift();
    $t = smallShift(day: '2026-12-05');
    $state = transferState();
    $totalBefore = (float) Shift::query()->sum('end_cash');

    $preview = $this->service->previewMove($f['shift'], $t['shift'], [$f['o1']->id, $f['o4']->id]);

    expect(transferState())->toBe($state)
        ->and($preview->renumbered)->toBe([['order_id' => $f['o1']->id, 'from' => 1, 'to' => 6]])
        ->and($preview->warnings[0])->toContain('أرقام الطلبات')
        ->and($preview->moved['orders'])->toBe(2)
        ->and($preview->moved['payments'])->toBe(2)
        ->and($preview->moved['order_returns'])->toBe(1);

    $transfer = $this->service->moveOrders($f['shift'], $t['shift'], [$f['o1']->id, $f['o4']->id], 'نقل خاطئ');

    $source = Shift::query()->findOrFail($f['shift']->id);
    $target = Shift::query()->findOrFail($t['shift']->id);
    $session = $t['sessions'][Terminal::default()->id];

    expect($transfer->kind)->toBe('move_orders')->and($transfer->created_shift)->toBeFalse()
        ->and(Order::query()->findOrFail($f['o1']->id)->shift_id)->toBe($target->id)
        ->and((int) Order::query()->findOrFail($f['o1']->id)->order_number)->toBe(6)
        ->and((int) Order::query()->findOrFail($f['o4']->id)->order_number)->toBe(4)
        ->and(Order::query()->where('shift_id', $source->id)->count())->toBe(2)
        ->and(Payment::query()->where('order_id', $f['o1']->id)->value('shift_id'))->toBe($target->id)
        ->and(Payment::query()->where('order_id', $f['o1']->id)->value('terminal_session_id'))->toBe($session->id)
        ->and(DB::table('order_returns')->where('id', $f['return']->id)->value('shift_id'))->toBe($target->id)
        ->and(DB::table('order_returns')->where('id', $f['return']->id)->value('terminal_session_id'))->toBe($session->id)
        ->and(AuditLog::query()->where('shift_id', $target->id)->where('context', 'test')->count())->toBe(2)
        // the orders moved whole, and the money in both drawers followed
        ->and((float) $source->end_cash)->toBe(300.0 - 100.0 - 50.0 + 25.0)
        ->and((float) $source->real_cash)->toBe(280.0)
        ->and((float) $source->losses_amount)->toBe(300.0 - 100.0 - 50.0 + 25.0 - 280.0)
        ->and((float) $target->end_cash)->toBe(250.0 + 100.0 + 50.0 - 25.0)
        ->and((float) $target->real_cash)->toBe((float) $t['shift']->real_cash)
        ->and((float) $session->fresh()->expected_cash)->toBe((float) $target->end_cash)
        // nothing was created or lost
        ->and((float) Shift::query()->sum('end_cash'))->toBe($totalBefore);

    expect(AuditLog::query()->where('context', 'shift_order_move')->where('reason', 'نقل خاطئ')->count())->toBe(2);

    $this->service->undo($transfer, $this->vendor);
    expect(transferState())->toBe($state);
});

it('puts moved money in the target drawer of the same sales point', function () {
    app(SettingsService::class)->set(SettingKey::FEATURE_MULTI_TERMINAL_ENABLED->value, true);
    app(SettingsService::class)->set(SettingKey::MAX_TERMINALS->value, '3');
    $front = Terminal::query()->create(['name' => 'كاشير ١']);
    $back = Terminal::query()->create(['name' => 'كاشير ٢']);

    $source = smallShift([$front, $back], '2026-12-04');
    $target = smallShift([$back, $front], '2026-12-05');

    // order #2 was taken on the back sales point
    $this->service->moveOrders($source['shift'], $target['shift'], [$source['orders'][2]->id], 'سبب');

    expect(Payment::query()->where('order_id', $source['orders'][2]->id)->value('terminal_session_id'))->toBe($target['sessions'][$back->id]->id)
        ->and(Order::query()->findOrFail($source['orders'][2]->id)->terminal_id)->toBe($back->id);
});

it('queues the moved orders and both shifts when paired', function () {
    $f = smallShift(day: '2026-12-04');
    $t = smallShift(day: '2026-12-05');
    pairPlatform();
    SyncOutbox::query()->delete();

    $this->service->moveOrders($f['shift'], $t['shift'], [$f['orders'][1]->id], 'سبب');

    $queued = fn (string $type, string $uuid) => SyncOutbox::query()->where('doc_type', $type)->where('doc_uuid', $uuid)->exists();
    expect($queued('order', $f['orders'][1]->uuid))->toBeTrue()
        ->and($queued('order', $f['orders'][2]->uuid))->toBeFalse()
        ->and($queued('shift', $f['shift']->uuid))->toBeTrue()
        ->and($queued('shift', $t['shift']->uuid))->toBeTrue()
        ->and(SyncOutbox::query()->where('doc_type', 'day_summary')->pluck('doc_key')->sort()->values()->all())->toBe(['2026-12-04', '2026-12-05']);
});

it('refuses non final orders, the same shift, open shifts, foreign orders and a missing reason', function () {
    $f = smallShift(day: '2026-12-04');
    $t = smallShift(day: '2026-12-05');
    $own = $f['orders'][1];

    DB::table('orders')->where('id', $own->id)->update(['status' => OrderStatus::PROCESSING->value]);
    expect(fn () => $this->service->previewMove($f['shift'], $t['shift'], [$own->id]))->toThrow(ShiftTransferException::class, 'المكتملة أو الملغاة');
    DB::table('orders')->where('id', $own->id)->update(['status' => OrderStatus::CANCELLED->value]);
    expect($this->service->previewMove($f['shift'], $t['shift'], [$own->id])->moved['orders'])->toBe(1);

    expect(fn () => $this->service->previewMove($f['shift'], $f['shift'], [$own->id]))->toThrow(ShiftTransferException::class, 'الوردية نفسها')
        ->and(fn () => $this->service->previewMove($f['shift'], $t['shift'], [$t['orders'][1]->id]))->toThrow(ShiftTransferException::class, 'لا تتبع الوردية المصدر')
        ->and(fn () => $this->service->previewMove($f['shift'], $t['shift'], []))->toThrow(ShiftTransferException::class, 'طلبًا واحدًا')
        ->and(fn () => $this->service->moveOrders($f['shift'], $t['shift'], [$own->id], ''))->toThrow(ShiftTransferException::class, 'سبب');

    DB::table('shifts')->where('id', $t['shift']->id)->update(['closed' => false, 'end_at' => null]);
    expect(fn () => $this->service->previewMove($f['shift'], $t['shift']->refresh(), [$own->id]))->toThrow(ShiftTransferException::class, 'وردية مفتوحة');
    expect(ShiftTransfer::query()->count())->toBe(0);
});

it('leaves payments taken in other shifts where they are', function () {
    $f = smallShift(day: '2026-12-04');
    $t = smallShift(day: '2026-12-05');
    $later = smallShift(day: '2026-12-06');

    // order #1 of the first shift was collected later, in the third shift
    $order = $f['orders'][1];
    DB::table('payments')->where('order_id', $order->id)->update(['shift_id' => $later['shift']->id, 'terminal_session_id' => array_values($later['sessions'])[0]->id]);

    $preview = $this->service->previewMove($f['shift'], $t['shift'], [$order->id]);
    expect(collect($preview->warnings)->contains(fn ($w) => str_contains($w, 'ورديات أخرى')))->toBeTrue();

    $this->service->moveOrders($f['shift'], $t['shift'], [$order->id], 'سبب');
    expect(Payment::query()->where('order_id', $order->id)->value('shift_id'))->toBe($later['shift']->id);
});
