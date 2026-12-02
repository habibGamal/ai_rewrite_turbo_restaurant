<?php

use App\Filament\Resources\PaymentMethods\Pages\CreatePaymentMethod;
use App\Filament\Resources\PaymentMethods\Pages\EditPaymentMethod;
use App\Filament\Resources\PaymentMethods\Pages\ListPaymentMethods;
use App\Filament\Resources\PaymentMethods\PaymentMethodResource;
use App\Models\Order;
use App\Models\OrderTypeRow;
use App\Models\PaymentMethod;
use App\Models\Shift;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Livewire\livewire;

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->admin = User::factory()->admin()->create();
    actingAs($this->admin);
});

it('lists payment methods ordered by sort_order', function () {
    livewire(ListPaymentMethods::class)
        ->assertSuccessful()
        ->assertCanSeeTableRecords(PaymentMethod::query()->ordered()->get(), inOrder: true);
});

it('creates a payment method with a custom code and order type restrictions', function () {
    $dineIn = OrderTypeRow::query()->where('code', 'dine_in')->firstOrFail();
    $takeaway = OrderTypeRow::query()->where('code', 'takeaway')->firstOrFail();

    livewire(CreatePaymentMethod::class)
        ->fillForm([
            'code' => 'vodafone_cash',
            'label' => 'فودافون كاش',
            'sort_order' => 10,
            'is_active' => true,
            'orderTypes' => [$dineIn->id, $takeaway->id],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $method = PaymentMethod::query()->where('code', 'vodafone_cash')->firstOrFail();

    expect($method->label)->toBe('فودافون كاش')
        ->and($method->sort_order)->toBe(10)
        ->and($method->is_active)->toBeTrue()
        ->and($method->is_protected)->toBeFalse()
        ->and($method->orderTypes()->pluck('order_types.id')->all())->toEqualCanonicalizing([$dineIn->id, $takeaway->id]);
});

it('auto-generates a unique slug code when omitted on create and allows empty order types', function () {
    livewire(CreatePaymentMethod::class)
        ->fillForm([
            'code' => '',
            'label' => 'إنستاباي',
            'sort_order' => 11,
            'is_active' => true,
            'orderTypes' => [],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $method = PaymentMethod::query()->where('label', 'إنستاباي')->firstOrFail();

    expect($method->code)->toMatch('/^[a-z][a-z0-9_]*$/')
        ->and($method->orderTypes()->count())->toBe(0);
});

it('rejects invalid and duplicate custom codes', function () {
    livewire(CreatePaymentMethod::class)
        ->fillForm([
            'code' => 'Bad Code!',
            'label' => 'غير صالح',
            'sort_order' => 12,
            'is_active' => true,
        ])
        ->call('create')
        ->assertHasFormErrors(['code']);

    livewire(CreatePaymentMethod::class)
        ->fillForm([
            'code' => 'cash',
            'label' => 'مكرر',
            'sort_order' => 12,
            'is_active' => true,
        ])
        ->call('create')
        ->assertHasFormErrors(['code']);
});

it('keeps code immutable on edit while updating label, sort_order, active state, and order types', function () {
    $dineIn = OrderTypeRow::query()->where('code', 'dine_in')->firstOrFail();
    $method = PaymentMethod::query()->create([
        'code' => 'wallet',
        'label' => 'محفظة',
        'sort_order' => 10,
        'is_active' => true,
    ]);

    livewire(EditPaymentMethod::class, ['record' => $method->getRouteKey()])
        ->assertFormFieldIsDisabled('code')
        ->fillForm([
            'code' => 'hacked_code',
            'label' => 'محفظة إلكترونية',
            'sort_order' => 20,
            'is_active' => false,
            'orderTypes' => [$dineIn->id],
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    $method->refresh();

    expect($method->code)->toBe('wallet')
        ->and($method->label)->toBe('محفظة إلكترونية')
        ->and($method->sort_order)->toBe(20)
        ->and($method->is_active)->toBeFalse()
        ->and($method->orderTypes()->pluck('order_types.id')->all())->toBe([$dineIn->id]);
});

it('prevents deactivating or deleting protected cash and card methods', function () {
    $cash = PaymentMethod::query()->where('code', 'cash')->firstOrFail();
    $card = PaymentMethod::query()->where('code', 'card')->firstOrFail();

    livewire(EditPaymentMethod::class, ['record' => $cash->getRouteKey()])
        ->assertFormFieldIsDisabled('is_active')
        ->assertActionDoesNotExist('delete')
        ->fillForm([
            'label' => 'كاش محدث',
            'is_active' => false,
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($cash->fresh()->label)->toBe('كاش محدث')
        ->and($cash->fresh()->is_active)->toBeTrue();

    livewire(ListPaymentMethods::class)
        ->assertTableActionHidden('delete', $cash)
        ->assertTableActionHidden('delete', $card)
        ->assertTableActionHidden('toggle_active', $cash)
        ->assertTableActionHidden('toggle_active', $card);
});

it('allows deleting unused unprotected methods and forces archiving instead of deleting used methods', function () {
    $unused = PaymentMethod::query()->create([
        'code' => 'unused_wallet',
        'label' => 'محفظة غير مستخدمة',
        'sort_order' => 10,
        'is_active' => true,
    ]);

    $used = PaymentMethod::query()->create([
        'code' => 'used_wallet',
        'label' => 'محفظة مستخدمة',
        'sort_order' => 11,
        'is_active' => true,
    ]);

    $shift = Shift::factory()->create(['user_id' => $this->admin->id]);
    $order = Order::factory()->create(['shift_id' => $shift->id, 'user_id' => $this->admin->id]);
    DB::table('payments')->insert([
        'order_id' => $order->id,
        'shift_id' => $shift->id,
        'amount' => 75,
        'method' => 'used_wallet',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    livewire(ListPaymentMethods::class)
        ->assertTableActionVisible('delete', $unused)
        ->assertTableActionHidden('delete', $used)
        ->assertTableActionVisible('toggle_active', $used)
        ->callTableAction('toggle_active', $used)
        ->callTableAction('delete', $unused);

    expect(PaymentMethod::query()->where('code', 'unused_wallet')->exists())->toBeFalse()
        ->and($used->fresh()->is_active)->toBeFalse();

    livewire(EditPaymentMethod::class, ['record' => $used->getRouteKey()])
        ->assertActionDoesNotExist('delete');
});

it('reorders payment methods via table reordering', function () {
    $cash = PaymentMethod::query()->where('code', 'cash')->firstOrFail();
    $card = PaymentMethod::query()->where('code', 'card')->firstOrFail();
    $talabat = PaymentMethod::query()->where('code', 'talabat_card')->firstOrFail();

    livewire(ListPaymentMethods::class)
        ->call('reorderTable', [
            (string) $talabat->getKey(),
            (string) $card->getKey(),
            (string) $cash->getKey(),
        ])
        ->assertHasNoErrors();

    expect(PaymentMethod::query()->ordered()->pluck('code')->all())
        ->toBe(['talabat_card', 'card', 'cash']);
});

it('enforces resource access for authorized manager roles and denies unauthorized users', function () {
    $managerRole = Role::create(['name' => 'manager', 'guard_name' => 'web']);
    $managerRole->givePermissionTo([
        'access_admin_panel',
        'view_payment_methods',
        'create_payment_methods',
        'update_payment_methods',
        'delete_payment_methods',
    ]);
    $manager = User::factory()->create();
    $manager->syncRoles(['manager']);

    actingAs($manager);
    get(PaymentMethodResource::getUrl('index', panel: 'admin'))->assertOk();
    get(PaymentMethodResource::getUrl('create', panel: 'admin'))->assertOk();

    $cashier = User::factory()->cashier()->create();
    actingAs($cashier);
    get(PaymentMethodResource::getUrl('index', panel: 'admin'))->assertForbidden();
    get(PaymentMethodResource::getUrl('create', panel: 'admin'))->assertForbidden();
});
