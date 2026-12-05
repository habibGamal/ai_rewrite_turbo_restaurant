<?php

use App\Enums\OptionalFeature;
use App\Filament\Resources\OrderReturns\OrderReturnResource;
use App\Filament\Resources\OrderReturns\Pages\ListOrderReturns;
use App\Filament\Resources\OrderReturns\Pages\ViewOrderReturn;
use App\Filament\Resources\OrderReturns\RelationManagers\ReturnedItemsRelationManager;
use App\Filament\Widgets\Returns\ReturnedProductsTable;
use App\Filament\Widgets\Returns\ReturnLinesTable;
use App\Filament\Widgets\Returns\ShiftReturnsTable;
use App\Models\OrderReturn;
use App\Models\OrderTypeRow;
use App\Services\FeatureService;
use App\Services\Orders\Instant\DirectReturnService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\SafetyNet;

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    app(FeatureService::class)->updateFeatures([
        OptionalFeature::RETURNS->value => true,
        OptionalFeature::DIRECT_ITEM_RETURNS->value => true,
    ]);

    ['user' => $this->user, 'shift' => $this->shift] = SafetyNet::till();
    OrderTypeRow::query()->where('code', 'instant_sale')->update(['is_active' => true]);
    $this->shirt = SafetyNet::product(price: 120, cost: 50, stock: 10, attributes: [
        'name' => 'قميص قطن',
        'barcode' => '998877665544',
    ]);
});

it('renders direct barcode returns with badge and price override audit across admin screens and report widgets', function () {
    $result = app(DirectReturnService::class)->process(
        clientUuid: (string) Str::uuid(),
        lines: [['product_id' => $this->shirt->id, 'quantity' => 2, 'unit_price' => 95]],
        reason: 'تعديل يدوي',
        shiftId: $this->shift->id,
        userId: $this->user->id,
        refundMethod: 'cash',
    );

    /** @var OrderReturn $return */
    $return = $result['return'];

    $this->get(OrderReturnResource::getUrl())->assertOk();
    $this->get(OrderReturnResource::getUrl('view', ['record' => $return]))->assertOk();

    Livewire::test(ListOrderReturns::class)
        ->assertCanSeeTableRecords([$return])
        ->assertSee('مرتجع بدون فاتورة');

    Livewire::test(ViewOrderReturn::class, ['record' => $return->getKey()])
        ->assertSee('مرتجع بدون فاتورة');

    Livewire::test(ReturnedItemsRelationManager::class, [
        'ownerRecord' => $return,
        'pageClass' => ViewOrderReturn::class,
    ])
        ->assertSee('قميص قطن')
        ->assertSee('تم التعديل من 120.00 ج.م');

    Livewire::test(ReturnLinesTable::class, [
        'filters' => [
            'filterType' => 'shifts',
            'shifts' => [$this->shift->id],
        ],
    ])
        ->assertSee('مرتجع بدون فاتورة')
        ->assertSee('قميص قطن')
        ->assertSee('تعديل السعر من 120.00 إلى 95.00');

    Livewire::test(ReturnedProductsTable::class, [
        'filters' => [
            'filterType' => 'shifts',
            'shifts' => [$this->shift->id],
        ],
    ])->assertSee('قميص قطن');

    Livewire::test(ShiftReturnsTable::class, [
        'filters' => [
            'filterType' => 'shifts',
            'shifts' => [$this->shift->id],
        ],
    ])
        ->assertSee('مرتجع بدون فاتورة')
        ->assertSee('قميص قطن')
        ->assertSee('تعديل سعر من 120.00 إلى 95.00');
});
