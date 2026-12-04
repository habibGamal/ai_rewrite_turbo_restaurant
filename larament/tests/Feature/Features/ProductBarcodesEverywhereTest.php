<?php

use App\Enums\OptionalFeature;
use App\Enums\ProductType;
use App\Filament\Components\Forms\DocumentBarcodeField;
use App\Filament\Components\Forms\ProductBarcodeSearch;
use App\Filament\Components\Forms\ProductSelector;
use App\Filament\Components\Forms\StocktakingProductSelector;
use App\Filament\Resources\InventoryItems\InventoryItemResource;
use App\Filament\Resources\InventoryItems\Pages\ListInventoryItems;
use App\Filament\Resources\InventoryItems\RelationManagers\UsedInProductsRelationManager;
use App\Filament\Resources\Orders\Pages\ViewOrder;
use App\Filament\Resources\Orders\RelationManagers\ItemsRelationManager;
use App\Models\InventoryItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductBarcode;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\FeatureService;
use App\Services\Products\PosProductSearchService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;

use function Pest\Laravel\actingAs;
use function Pest\Livewire\livewire;

uses(RefreshDatabase::class);

function everywhereProduct(string $name, string $barcode, ?string $alternate = null): Product
{
    $product = Product::factory()->create([
        'name' => $name,
        'barcode' => $barcode,
        'type' => ProductType::Consumable,
        'price' => 10,
        'legacy' => false,
        'is_active' => true,
        'cost' => 5,
    ]);

    if ($alternate !== null) {
        ProductBarcode::create(['product_id' => $product->id, 'barcode' => $alternate, 'pack_quantity' => 12]);
    }

    return $product;
}

it('shows and searches the barcode on inventory items only when product barcodes are on', function () {
    actingAs(User::factory()->admin()->create());

    $coffee = everywhereProduct('قهوة', '6221000012345', '9990001112223');
    $tea = everywhereProduct('شاي', '6221000099999');
    $coffeeStock = InventoryItem::query()->firstOrCreate(['product_id' => $coffee->id, 'warehouse_id' => Warehouse::default()->id], ['quantity' => 5]);
    $teaStock = InventoryItem::query()->firstOrCreate(['product_id' => $tea->id, 'warehouse_id' => Warehouse::default()->id], ['quantity' => 5]);

    livewire(ListInventoryItems::class)
        ->assertTableColumnHidden('product.barcode')
        ->assertDontSee('6221000012345');

    app(FeatureService::class)->enable(OptionalFeature::PRODUCT_BARCODES);

    livewire(ListInventoryItems::class)
        ->assertTableColumnVisible('product.barcode')
        ->assertSee('6221000012345')
        ->searchTable('6221000012345')
        ->assertCanSeeTableRecords([$coffeeStock])
        ->assertCanNotSeeTableRecords([$teaStock])
        ->searchTable('9990001112223')
        ->assertCanSeeTableRecords([$coffeeStock])
        ->assertCanNotSeeTableRecords([$teaStock]);

    expect(InventoryItemResource::getRelations())->toContain(
        UsedInProductsRelationManager::class,
    );
});

it('shows and searches the barcode on the order items relation manager', function () {
    actingAs(User::factory()->admin()->create());

    $coffee = everywhereProduct('قهوة', '6221000012345', '9990001112223');
    $tea = everywhereProduct('شاي', '6221000099999');
    $order = Order::factory()->create();
    $coffeeLine = OrderItem::factory()->create(['order_id' => $order->id, 'product_id' => $coffee->id, 'quantity' => 1, 'price' => 10, 'cost' => 5, 'total' => 10]);
    $teaLine = OrderItem::factory()->create(['order_id' => $order->id, 'product_id' => $tea->id, 'quantity' => 1, 'price' => 10, 'cost' => 5, 'total' => 10]);

    $manager = fn () => livewire(ItemsRelationManager::class, ['ownerRecord' => $order, 'pageClass' => ViewOrder::class]);

    $manager()->assertTableColumnHidden('product.barcode')->assertDontSee('6221000012345');

    app(FeatureService::class)->enable(OptionalFeature::PRODUCT_BARCODES);

    $manager()
        ->assertTableColumnVisible('product.barcode')
        ->assertSee('6221000012345')
        ->searchTable('6221000099999')
        ->assertCanSeeTableRecords([$teaLine])
        ->assertCanNotSeeTableRecords([$coffeeLine])
        ->searchTable('9990001112223')
        ->assertCanSeeTableRecords([$coffeeLine])
        ->assertCanNotSeeTableRecords([$teaLine]);
});

it('turns the document barcode field on with product barcodes', function () {
    $features = app(FeatureService::class);

    expect(DocumentBarcodeField::enabled())->toBeFalse();

    $features->enable(OptionalFeature::PRODUCT_BARCODES);

    expect(DocumentBarcodeField::enabled())->toBeTrue();
});

it('finds products in the product selectors by primary or alternate barcode and shows it in the label', function () {
    actingAs(User::factory()->admin()->create());

    $coffee = everywhereProduct('قهوة', '6221000012345', '9990001112223');
    $tea = everywhereProduct('شاي', '6221000099999');

    $labels = fn (Builder $query, string $term) => array_keys(ProductBarcodeSearch::results($query, $term));

    // Off: no barcode in labels, no barcode search wiring on the selectors.
    expect(ProductBarcodeSearch::suffix($coffee->barcode))->toBe('');
    expect(ProductSelector::make()->getSearchResults('6221000012345'))->toBe([])
        ->and(StocktakingProductSelector::make()->getSearchResults('6221000012345'))->toBe([]);

    app(FeatureService::class)->enable(OptionalFeature::PRODUCT_BARCODES);

    $product = fn (): Builder => Product::query();

    expect($labels($product(), '6221000012345'))->toBe([$coffee->id])
        ->and($labels($product(), '9990001112223'))->toBe([$coffee->id])
        ->and($labels($product(), '99999'))->toBe([$tea->id])
        ->and($labels($product(), 'قهوة'))->toBe([$coffee->id]);

    foreach ([ProductSelector::make(), StocktakingProductSelector::make()] as $selector) {
        $found = $selector->getSearchResults('9990001112223');

        expect(array_keys($found))->toBe([$coffee->id])
            ->and($found[$coffee->id])->toContain('[6221000012345]')
            ->and(array_keys($selector->getSearchResults('6221000099999')))->toBe([$tea->id]);
    }

    expect(ProductBarcodeSearch::options(Product::query()->orderBy('name')))
        ->toMatchArray([$coffee->id => 'قهوة [6221000012345]']);
});

it('matches the cashier search by typed part of a barcode only when product barcodes are on', function () {
    $coffee = everywhereProduct('قهوة', '6221000012345', '9990001112223');
    $search = app(PosProductSearchService::class);

    expect($search->search('takeaway', '62210000')->pluck('id')->all())->toBe([]);

    app(FeatureService::class)->enable(OptionalFeature::PRODUCT_BARCODES);

    expect($search->search('takeaway', '62210000')->pluck('id')->all())->toBe([$coffee->id])
        ->and($search->search('takeaway', '999000111')->pluck('id')->all())->toBe([$coffee->id]);
});
