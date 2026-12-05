<?php

use App\Enums\AuditAction;
use App\Enums\ProductType;
use App\Exceptions\ProductInUseException;
use App\Filament\Resources\ConsumableProducts\Pages\EditConsumableProduct;
use App\Models\AuditLog;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductComponent;
use App\Models\User;
use App\Modules\Manufacturing\Filament\Resources\ManufacturedProducts\Pages\EditManufacturedProduct;
use App\Modules\Manufacturing\Filament\Resources\ManufacturedProducts\Pages\ListManufacturedProducts;
use App\Support\ProductDeletionGuard;
use Filament\Actions\DeleteAction;

use function Pest\Laravel\actingAs;
use function Pest\Livewire\livewire;

beforeEach(function () {
    actingAs(User::factory()->admin()->create());
});

function sellProduct(Product $product): OrderItem
{
    $order = Order::factory()->create();

    return OrderItem::factory()->create(['order_id' => $order->id, 'product_id' => $product->id]);
}

it('refuses to delete a sold product and keeps its order lines', function () {
    $product = Product::factory()->create(['type' => ProductType::Manufactured, 'name' => 'وجبة نصف فراخ']);
    $line = sellProduct($product);

    expect(fn () => $product->delete())->toThrow(ProductInUseException::class, 'طلبات البيع');

    expect(Product::find($product->id))->not->toBeNull()
        ->and(OrderItem::find($line->id))->not->toBeNull();
});

it('refuses to delete a product used as a recipe component', function () {
    $component = Product::factory()->create(['type' => ProductType::RawMaterial]);
    $meal = Product::factory()->create(['type' => ProductType::Manufactured]);
    ProductComponent::create(['product_id' => $meal->id, 'component_id' => $component->id, 'quantity' => 1]);

    expect(app(ProductDeletionGuard::class)->usages($component))->toBe(['مكونات منتجات أخرى'])
        ->and(app(ProductDeletionGuard::class)->canDelete($meal))->toBeTrue();
});

it('deletes an unused product and records it in the audit log', function () {
    $product = Product::factory()->create(['type' => ProductType::Consumable, 'name' => 'منتج تجريبي']);

    $product->delete();

    $log = AuditLog::query()->latest('id')->first();
    expect(Product::find($product->id))->toBeNull()
        ->and($log->action)->toBe(AuditAction::DELETED)
        ->and($log->auditable_id)->toBe($product->id)
        ->and($log->context)->toBe('product')
        ->and($log->old_values['name'])->toBe('منتج تجريبي');
});

it('shows a notification instead of deleting a sold product from the edit page', function () {
    $product = Product::factory()->create(['type' => ProductType::Manufactured]);
    sellProduct($product);

    livewire(EditManufacturedProduct::class, ['record' => $product->getRouteKey()])
        ->callAction(DeleteAction::class)
        ->assertNotified('تعذّر حذف المنتج');

    expect(Product::find($product->id))->not->toBeNull();
});

it('still deletes an unused product from the edit page', function () {
    $product = Product::factory()->create(['type' => ProductType::Consumable]);

    livewire(EditConsumableProduct::class, ['record' => $product->getRouteKey()])
        ->callAction(DeleteAction::class);

    expect(Product::find($product->id))->toBeNull();
});

it('bulk delete deletes nothing when one selected product was sold', function () {
    $products = Product::factory(3)->create(['type' => ProductType::Manufactured]);
    sellProduct($products[1]);

    livewire(ListManufacturedProducts::class)
        ->callTableBulkAction('delete', $products)
        ->assertNotified('تعذّر حذف المنتجات');

    expect(Product::whereIn('id', $products->pluck('id'))->count())->toBe(3);
});
