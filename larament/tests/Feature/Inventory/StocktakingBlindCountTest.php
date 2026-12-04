<?php

use App\Enums\ProductType;
use App\Filament\Resources\Stocktakings\Pages\CreateStocktaking;
use App\Filament\Resources\Stocktakings\Pages\EditStocktaking;
use App\Filament\Resources\Stocktakings\Pages\ViewStocktaking;
use App\Filament\Resources\Stocktakings\RelationManagers\ItemsRelationManager;
use App\Models\Category;
use App\Models\InventoryItem;
use App\Models\Product;
use App\Models\Stocktaking;
use App\Models\StocktakingItem;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\StocktakingVisibility;
use Database\Seeders\RolesAndPermissionsSeeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

use function Pest\Laravel\actingAs;
use function Pest\Livewire\livewire;

function stocktakingUser(bool $canSeeStock): User
{
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $permissions = ['access_admin_panel', 'view_stocktakings', 'create_stocktakings', 'update_stocktakings'];
    if ($canSeeStock) {
        $permissions[] = StocktakingVisibility::STOCK_QUANTITY_PERMISSION;
    }

    foreach ($permissions as $name) {
        Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $role = Role::firstOrCreate(['name' => $canSeeStock ? 'stock_counter_full' : 'stock_counter_blind', 'guard_name' => 'web']);
    $role->syncPermissions($permissions);

    $user = User::factory()->create();
    $user->syncRoles([$role]);

    return $user;
}

function stocktakingProduct(float $stock): Product
{
    $product = Product::create([
        'category_id' => Category::firstOrCreate(['name' => 'خامات'], ['status' => true])->id,
        'name' => 'سكر',
        'type' => ProductType::RawMaterial,
        'price' => 20,
        'cost' => 10,
        'min_stock' => 0,
        'unit' => 'kg',
    ]);

    InventoryItem::updateOrCreate(
        ['product_id' => $product->id, 'warehouse_id' => Warehouse::default()->id],
        ['quantity' => $stock],
    );

    return $product;
}

it('seeds the permission and the admin role holds it', function () {
    $this->seed(RolesAndPermissionsSeeder::class);

    expect(Permission::where('name', StocktakingVisibility::STOCK_QUANTITY_PERMISSION)->exists())->toBeTrue()
        ->and(Role::findByName('admin')->hasPermissionTo(StocktakingVisibility::STOCK_QUANTITY_PERMISSION))->toBeTrue();
});

it('keeps the system quantity out of the create form state for a blind user', function () {
    $product = stocktakingProduct(50);
    actingAs(stocktakingUser(false));

    $component = livewire(CreateStocktaking::class)
        ->fillForm(['stocktaking_product_selector' => $product->id]);

    $items = array_values($component->get('data.items'));

    expect($items)->toHaveCount(1)
        ->and($items[0])->not->toHaveKey('stock_quantity')
        ->and($items[0])->not->toHaveKey('total')
        ->and($component->get('data'))->not->toHaveKey('total');

    $component->assertFormFieldDoesNotExist('total')
        ->assertDontSee('الكمية الأصلية')
        ->assertDontSee('الفرق (ج.م)');
});

it('still shows the system quantity in the create form to a permitted user', function () {
    $product = stocktakingProduct(50);
    actingAs(stocktakingUser(true));

    $component = livewire(CreateStocktaking::class)
        ->fillForm(['stocktaking_product_selector' => $product->id]);

    $items = array_values($component->get('data.items'));

    expect((float) $items[0]['stock_quantity'])->toBe(50.0)
        ->and((float) $items[0]['total'])->toBe(-500.0);

    $component->assertFormFieldExists('total')
        ->assertSee('الكمية الأصلية')
        ->assertSee('الفرق (ج.م)');

    $key = array_key_first($component->get('data.items'));
    $component->set("data.items.{$key}.real_quantity", 48)
        ->call('create')
        ->assertHasNoFormErrors();

    $item = Stocktaking::latest('id')->first()->items()->first();

    expect((float) $item->stock_quantity)->toBe(50.0)
        ->and((float) $item->total)->toBe(-20.0);
});

it('captures the system quantity on the server when a blind user saves', function () {
    $product = stocktakingProduct(50);
    actingAs(stocktakingUser(false));

    $component = livewire(CreateStocktaking::class)
        ->fillForm(['stocktaking_product_selector' => $product->id]);

    $key = array_key_first($component->get('data.items'));

    $component
        ->set("data.items.{$key}.real_quantity", 47)
        ->set("data.items.{$key}.stock_quantity", 47) // forged: must be ignored
        ->call('create')
        ->assertHasNoFormErrors();

    $stocktaking = Stocktaking::latest('id')->first();
    $item = $stocktaking->items()->first();

    expect((float) $item->stock_quantity)->toBe(50.0)
        ->and((float) $item->real_quantity)->toBe(47.0)
        ->and((float) $item->total)->toBe(-30.0)
        ->and((float) $stocktaking->total)->toBe(-30.0);
});

it('keeps the counted snapshot and hides it when a blind user edits', function () {
    $product = stocktakingProduct(50);
    $stocktaking = Stocktaking::create([
        'user_id' => User::factory()->create()->id,
        'warehouse_id' => Warehouse::default()->id,
        'total' => -50,
    ]);
    StocktakingItem::create([
        'stocktaking_id' => $stocktaking->id,
        'product_id' => $product->id,
        'stock_quantity' => 45,
        'real_quantity' => 40,
        'price' => 10,
        'total' => -50,
    ]);

    actingAs(stocktakingUser(false));

    $component = livewire(EditStocktaking::class, ['record' => $stocktaking->getRouteKey()]);

    $items = $component->get('data.items');
    $key = array_key_first($items);

    expect($items[$key])->not->toHaveKey('stock_quantity')
        ->and($items[$key])->not->toHaveKey('total')
        ->and($component->get('data'))->not->toHaveKey('total');

    $component->set("data.items.{$key}.real_quantity", 44)
        ->call('save')
        ->assertHasNoFormErrors();

    $item = $stocktaking->items()->first();

    expect((float) $item->stock_quantity)->toBe(45.0)
        ->and((float) $item->total)->toBe(-10.0)
        ->and((float) $stocktaking->fresh()->total)->toBe(-10.0);
});

it('recaptures the system quantity when a blind user moves the count to another warehouse', function () {
    $product = stocktakingProduct(50);
    $other = Warehouse::factory()->create(['is_active' => true]);
    InventoryItem::updateOrCreate(['product_id' => $product->id, 'warehouse_id' => $other->id], ['quantity' => 12]);

    $stocktaking = Stocktaking::create([
        'user_id' => User::factory()->create()->id,
        'warehouse_id' => Warehouse::default()->id,
        'total' => 0,
    ]);
    StocktakingItem::create([
        'stocktaking_id' => $stocktaking->id,
        'product_id' => $product->id,
        'stock_quantity' => 50,
        'real_quantity' => 10,
        'price' => 10,
        'total' => -400,
    ]);

    actingAs(stocktakingUser(false));

    livewire(EditStocktaking::class, ['record' => $stocktaking->getRouteKey()])
        ->fillForm(['warehouse_id' => $other->id])
        ->call('save')
        ->assertHasNoFormErrors();

    $item = $stocktaking->items()->first();

    expect((float) $item->stock_quantity)->toBe(12.0)
        ->and((float) $item->total)->toBe(-20.0)
        ->and((int) $stocktaking->fresh()->warehouse_id)->toBe($other->id);
});

it('leaves the view page unchanged for a blind user', function () {
    $product = stocktakingProduct(50);
    $stocktaking = Stocktaking::create([
        'user_id' => User::factory()->create()->id,
        'warehouse_id' => Warehouse::default()->id,
        'total' => -50,
    ]);
    StocktakingItem::create([
        'stocktaking_id' => $stocktaking->id,
        'product_id' => $product->id,
        'stock_quantity' => 45,
        'real_quantity' => 40,
        'price' => 10,
        'total' => -50,
    ]);

    actingAs(stocktakingUser(false));

    livewire(ItemsRelationManager::class, ['ownerRecord' => $stocktaking, 'pageClass' => ViewStocktaking::class])
        ->assertCanRenderTableColumn('stock_quantity')
        ->assertCanRenderTableColumn('variance');
});
