<?php

use App\Filament\Pages\ShiftTransferTools;
use App\Models\Shift;
use App\Models\ShiftTransfer;
use App\Models\User;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Livewire\livewire;

require_once __DIR__.'/ShiftTransferFixtures.php';

it('is closed to the customer admin and to cashiers', function () {
    actingAs(User::factory()->admin()->create());
    get(ShiftTransferTools::getUrl())->assertForbidden();
    expect(ShiftTransferTools::shouldRegisterNavigation())->toBeFalse();

    actingAs(User::factory()->cashier()->create());
    expect(ShiftTransferTools::canAccess())->toBeFalse();
});

it('shows the page to the vendor', function () {
    actingAs(User::factory()->vendor()->create());

    get(ShiftTransferTools::getUrl())->assertSuccessful()->assertSee('تقسيم الورديات ونقل الطلبات');
    expect(ShiftTransferTools::shouldRegisterNavigation())->toBeTrue();
});

it('previews, splits and undoes a shift from the page', function () {
    actingAs(User::factory()->vendor()->create());
    $f = twoDayShift();

    $page = livewire(ShiftTransferTools::class)
        ->set('splitData.shift_id', $f['shift']->id)
        ->assertSet('splitData.cut_at', fn ($value) => str_starts_with((string) $value, '2026-12-02 04:10'))
        ->set('splitData.cut_at', '2026-12-02 02:00:00')
        ->call('previewSplit')
        ->assertSet('splitPreview.after.target.orders_count', 1)
        ->assertSee('معاينة العملية');

    expect(Shift::query()->count())->toBe(1);

    // A reason is required to execute
    $page->set('splitData.reason', '')->call('executeSplit');
    expect(Shift::query()->count())->toBe(1);

    $page->set('splitData.reason', 'نسي الكاشير الإغلاق')->call('executeSplit')->assertSet('splitPreview', null);
    expect(Shift::query()->count())->toBe(2);

    $transfer = ShiftTransfer::query()->sole();
    $page->assertCanSeeTableRecords([$transfer])
        ->callTableAction('undo', $transfer);

    expect(Shift::query()->count())->toBe(1)->and($transfer->fresh()->undone_at)->not->toBeNull();
});

it('shows a refusal as a message and keeps the data', function () {
    actingAs(User::factory()->vendor()->create());
    $f = twoDayShift();

    livewire(ShiftTransferTools::class)
        ->set('splitData.shift_id', $f['shift']->id)
        ->set('splitData.cut_at', '2026-12-09 02:00:00')
        ->call('previewSplit')
        ->assertNotified()
        ->assertSet('splitPreview', null);

    expect(Shift::query()->count())->toBe(1);
});

it('previews and moves orders from the page', function () {
    actingAs(User::factory()->vendor()->create());
    $f = smallShift(day: '2026-12-04');
    $t = smallShift(day: '2026-12-05');

    livewire(ShiftTransferTools::class)
        ->set('activeTab', 'move')
        ->set('moveData.source_id', $f['shift']->id)
        ->set('moveData.order_ids', [$f['orders'][1]->id])
        ->set('moveData.target_id', $t['shift']->id)
        ->call('previewMove')
        ->assertSet('movePreview.moved.orders', 1)
        ->set('moveData.reason', 'طلب في الوردية الخطأ')
        ->call('executeMove')
        ->assertSet('movePreview', null);

    expect($f['orders'][1]->fresh()->shift_id)->toBe($t['shift']->id)
        ->and(ShiftTransfer::query()->sole()->kind)->toBe('move_orders');
});
