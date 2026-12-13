<?php

use App\Enums\OptionalFeature;
use App\Enums\SettingKey;
use App\Filament\Pages\AllProducts;
use App\Filament\Pages\Settings;
use App\Filament\Products\ProductTypeScreens;
use App\Filament\Resources\ConsumableProducts\ConsumableProductResource;
use App\Filament\Resources\PurchaseInvoices\Pages\ListPurchaseInvoices;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductBarcode;
use App\Models\User;
use App\Modules\BusinessType;
use App\Modules\Manufacturing\Filament\Resources\ManufacturedProducts\ManufacturedProductResource;
use App\Modules\Manufacturing\Filament\Resources\RawMaterialProducts\RawMaterialProductResource;
use App\Modules\Module;
use App\Modules\Restaurant\Filament\Resources\KitchenStations\KitchenStationResource;
use App\Modules\Restaurant\Filament\Resources\KitchenStations\Pages\ListKitchenStations;
use App\Services\FeatureService;
use App\Services\SettingsService;
use App\Support\AdminUi;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Tests\Support\NavigationSnapshot;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Livewire\livewire;

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    NavigationSnapshot::enableEverything();
    $this->admin = User::factory()->admin()->create();
});

function p3Audience(string $audience): void
{
    app(SettingsService::class)->set(SettingKey::ADMIN_UI_AUDIENCE->value, $audience);
    AdminUi::flush();
}

/** A panel user holding exactly these permissions and no role. */
function p3User(array $permissions): User
{
    $user = User::factory()->create();
    $user->syncRoles([]);
    $user->syncPermissions(['access_admin_panel', ...$permissions]);

    return $user->fresh();
}

// --- Settings --------------------------------------------------------------

it('shows the settings search box only in the new UI', function () {
    actingAs($this->admin);

    p3Audience('everyone');
    get(Settings::getUrl())->assertOk()->assertSee('ابحث في الإعدادات')->assertSee('data-settings-filtered', false);

    p3Audience('off');
    get(Settings::getUrl())->assertOk()->assertDontSee('ابحث في الإعدادات')->assertDontSee('data-settings-filtered', false);
});

it('opens the tab named by ?tab= in the new UI', function () {
    actingAs($this->admin);
    p3Audience('everyone');

    foreach ([Settings::TAB_PURCHASES => 'إعدادات خاصة بفواتير الشراء', Settings::TAB_KDS => 'إعدادات نظام عرض المطبخ', Settings::TAB_SHIFTS => 'إعدادات خاصة بإدارة الورديات'] as $tab => $text) {
        $html = get(Settings::getUrl(['tab' => $tab]))->assertOk()->getContent();

        expect($html)->toContain('data-tab-key="'.$tab.'"')
            ->and($html)->toContain($text);

        // The requested tab is the active one: Alpine gets its position as the starting tab.
        $position = array_search($tab, ['general', 'restaurant', 'branches', 'shifts', 'cashier', 'purchases', 'kds', 'diagnostics'], true) + 1;
        expect($html)->toContain('activeTab: '.$position.',');
    }
});

it('has a stable key for every settings tab in the new UI and keeps the label keys in the old one', function () {
    actingAs($this->admin);

    p3Audience('everyone');
    $new = get(Settings::getUrl())->assertOk()->getContent();
    foreach (['general', 'restaurant', 'branches', 'shifts', 'cashier', 'purchases', 'kds', 'diagnostics'] as $tab) {
        expect($new)->toContain('data-tab-key="'.$tab.'"');
    }

    p3Audience('off');
    $old = get(Settings::getUrl())->assertOk()->getContent();
    foreach (['general', 'purchases', 'kds'] as $tab) {
        expect($old)->not->toContain('data-tab-key="'.$tab.'"');
    }
    // Filament's own label-derived keys, exactly as before the new UI.
    expect($old)->toContain('data-tab-key="aladadat-alamt::data::tab"');
});

it('ignores ?tab= names in the old UI', function () {
    actingAs($this->admin);
    p3Audience('off');

    $html = get(Settings::getUrl(['tab' => 'kds']))->assertOk()->getContent();

    expect($html)->toContain('activeTab: 1,');
});

it('gives a user who opted out of the new UI exactly the old settings page', function () {
    actingAs($this->admin);

    p3Audience('off');
    $off = get(Settings::getUrl())->getContent();

    p3Audience('everyone');
    AdminUi::setPrefersOld($this->admin, true);
    actingAs($this->admin->fresh());
    $optedOut = get(Settings::getUrl())->getContent();

    $tabKeys = fn (string $html): array => (preg_match_all('/data-tab-key="([^"]*)"/', $html, $m) ? $m[1] : []);

    expect($optedOut)->not->toContain('ابحث في الإعدادات')->not->toContain('data-settings-filtered')
        ->and($tabKeys($optedOut))->toBe($tabKeys($off))->not->toBe([])
        ->and(substr_count($optedOut, 'fi-sc-tabs'))->toBe(substr_count($off, 'fi-sc-tabs'));
});

it('saves the settings form the same from the new UI', function () {
    actingAs($this->admin);
    p3Audience('everyone');

    livewire(Settings::class, ['tab' => 'purchases'])
        ->assertOk()
        ->call('save')
        ->assertHasNoErrors();
});

it('links the kitchen stations list to the KDS tab, in the new UI only', function () {
    actingAs($this->admin);

    p3Audience('everyone');
    $url = Settings::getUrl(['tab' => Settings::TAB_KDS]);
    livewire(ListKitchenStations::class)->assertActionVisible('settings-kds')->assertSee('إعدادات شاشة المطبخ');
    get(KitchenStationResource::getUrl())->assertOk()->assertSee($url, false);

    p3Audience('off');
    livewire(ListKitchenStations::class)->assertActionHidden('settings-kds');
});

it('links the purchase invoices list to the purchases tab, in the new UI only', function () {
    actingAs($this->admin);

    p3Audience('everyone');
    livewire(ListPurchaseInvoices::class)->assertActionVisible('settings-purchases')->assertSee('إعدادات المشتريات');

    p3Audience('off');
    livewire(ListPurchaseInvoices::class)->assertActionHidden('settings-purchases');
});

it('shows the settings links only to a user who can open Settings', function () {
    p3Audience('everyone');
    actingAs(p3User(['view_purchase_invoices']));

    livewire(ListPurchaseInvoices::class)->assertActionHidden('settings-purchases');
});

// --- All products ----------------------------------------------------------

function p3Products(): array
{
    $category = Category::factory()->create(['name' => 'فئة العينة']);

    return [
        'manufactured' => Product::factory()->create(['name' => 'برجر مصنع', 'type' => 'manufactured', 'category_id' => $category->id, 'price' => 90, 'cost' => 41.37, 'legacy' => false]),
        'raw' => Product::factory()->create(['name' => 'دقيق خام', 'type' => 'raw_material', 'category_id' => $category->id, 'price' => 10, 'cost' => 7.31, 'legacy' => false]),
        'consumable' => Product::factory()->create(['name' => 'مشروب غازي', 'type' => 'consumable', 'category_id' => $category->id, 'price' => 15, 'cost' => 9.83, 'legacy' => false]),
    ];
}

it('lists every product type for an admin with a type badge, category and price', function () {
    $products = p3Products();
    p3Audience('everyone');
    actingAs($this->admin);

    livewire(AllProducts::class)
        ->assertOk()
        ->assertCanSeeTableRecords(array_values($products))
        ->assertSee('منتج مُصنع')->assertSee('مادة خام')->assertSee('منتج استهلاكي')
        ->assertSee('فئة العينة')
        ->assertTableColumnExists('type')->assertTableColumnExists('category.name')->assertTableColumnExists('price')
        ->assertTableColumnDoesNotExist('cost')->assertTableColumnDoesNotExist('profit');
});

it('never shows a cost or profit value', function () {
    p3Products();
    p3Audience('everyone');
    actingAs($this->admin);

    livewire(AllProducts::class)->assertDontSee('41.37')->assertDontSee('7.31')->assertDontSee('9.83')->assertDontSee('التكلفة')->assertDontSee('الربح');
});

it('filters by type', function () {
    $products = p3Products();
    p3Audience('everyone');
    actingAs($this->admin);

    livewire(AllProducts::class)
        ->filterTable('type', 'raw_material')
        ->assertCanSeeTableRecords([$products['raw']])
        ->assertCanNotSeeTableRecords([$products['manufactured'], $products['consumable']]);
});

it('searches by name, and by barcode only while the barcode feature is on', function () {
    $products = p3Products();
    $products['consumable']->update(['barcode' => '6221234567890']);
    ProductBarcode::query()->create(['product_id' => $products['raw']->id, 'barcode' => 'ALT-777', 'is_primary' => false]);
    p3Audience('everyone');
    actingAs($this->admin);

    app(FeatureService::class)->updateFeatures([OptionalFeature::PRODUCT_BARCODES->value => false]);
    livewire(AllProducts::class)
        ->searchTable('دقيق')
        ->assertCanSeeTableRecords([$products['raw']])->assertCanNotSeeTableRecords([$products['manufactured'], $products['consumable']])
        ->searchTable('6221234567890')
        ->assertCanNotSeeTableRecords(array_values($products));

    app(FeatureService::class)->updateFeatures([OptionalFeature::PRODUCT_BARCODES->value => true]);
    livewire(AllProducts::class)
        ->searchTable('6221234567890')
        ->assertCanSeeTableRecords([$products['consumable']])->assertCanNotSeeTableRecords([$products['raw'], $products['manufactured']])
        ->searchTable('ALT-777')
        ->assertCanSeeTableRecords([$products['raw']])->assertCanNotSeeTableRecords([$products['consumable']])
        ->assertTableColumnExists('barcode');
});

it('lists only the types whose screen the user can open', function () {
    $products = p3Products();
    p3Audience('everyone');
    actingAs($this->admin);

    app(FeatureService::class)->setBusinessType(BusinessType::FASHION);
    app(FeatureService::class)->setModules([Module::RETAIL->value]);

    expect(array_keys(ProductTypeScreens::open()))->toBe(['consumable']);

    livewire(AllProducts::class)
        ->assertCanSeeTableRecords([$products['consumable']])
        ->assertCanNotSeeTableRecords([$products['manufactured'], $products['raw']]);

    // Without the permission no type is open and the page is not reachable.
    actingAs(p3User(['view_orders']));
    expect(ProductTypeScreens::open())->toBe([])->and(AllProducts::canAccess())->toBeFalse();
    get(AllProducts::getUrl())->assertForbidden();
});

it('opens the edit page of the right type on a row click, or the view page without edit rights', function () {
    $products = p3Products();
    p3Audience('everyone');
    actingAs($this->admin);

    $component = livewire(AllProducts::class);
    $table = $component->instance()->getTable();

    expect($table->getRecordUrl($products['manufactured']))->toBe(ManufacturedProductResource::getUrl('edit', ['record' => $products['manufactured']]))
        ->and($table->getRecordUrl($products['raw']))->toBe(RawMaterialProductResource::getUrl('edit', ['record' => $products['raw']]))
        ->and($table->getRecordUrl($products['consumable']))->toBe(ConsumableProductResource::getUrl('edit', ['record' => $products['consumable']]));

    foreach ($products as $product) {
        get($table->getRecordUrl($product))->assertOk();
    }

    actingAs(p3User(['view_products']));
    $viewOnly = livewire(AllProducts::class)->instance()->getTable();

    expect($viewOnly->getRecordUrl($products['consumable']))->toBe(ConsumableProductResource::getUrl('view', ['record' => $products['consumable']]));
});

it('asks for the type first, then opens that type\'s create page', function () {
    p3Audience('everyone');
    actingAs($this->admin);

    livewire(AllProducts::class)
        ->assertTableActionVisible('createProduct')
        ->callTableAction('createProduct', data: ['type' => 'raw_material'])
        ->assertRedirect(RawMaterialProductResource::getUrl('create'));

    livewire(AllProducts::class)
        ->callTableAction('createProduct', data: ['type' => 'consumable'])
        ->assertRedirect(ConsumableProductResource::getUrl('create'));

    livewire(AllProducts::class)
        ->callTableAction('createProduct', data: ['type' => ''])
        ->assertHasTableActionErrors(['type' => 'required']);
});

it('offers only the types the user may create, and no create action without any', function () {
    p3Audience('everyone');

    actingAs(p3User(['view_products', 'create_products']));
    expect(array_keys(ProductTypeScreens::creatable()))->toBe(['manufactured', 'raw_material', 'consumable']);

    app(FeatureService::class)->setBusinessType(BusinessType::FASHION);
    app(FeatureService::class)->setModules([Module::RETAIL->value]);
    expect(array_keys(ProductTypeScreens::creatable()))->toBe(['consumable']);

    actingAs(p3User(['view_products']));
    expect(ProductTypeScreens::creatable())->toBe([]);
    livewire(AllProducts::class)->assertTableActionHidden('createProduct');
});

it('names real resources for every product type', function () {
    foreach (ProductTypeScreens::all() as $resource) {
        expect(class_exists($resource))->toBeTrue("{$resource} does not exist");
    }
});

// --- Sidebar ---------------------------------------------------------------

it('puts كل المنتجات first in المنتجات and hides the per-type links in the new sidebar', function () {
    p3Audience('everyone');
    $items = collect(NavigationSnapshot::of($this->admin))->firstWhere('group', 'المنتجات')['items'];
    $labels = array_column($items, 'label');

    expect($labels[0])->toBe('كل المنتجات')
        ->and($items[0]['url'])->toBe(AllProducts::getUrl())
        ->and($labels)->not->toContain('المنتجات المصنعة', 'المواد الخام', 'المنتجات الاستهلاكية')
        ->and($labels)->toContain('الموديلات', 'الفئات');

    // The per-type pages and routes stay.
    actingAs($this->admin);
    get(ConsumableProductResource::getUrl())->assertOk();
    get(ManufacturedProductResource::getUrl())->assertOk();
});

it('keeps the three per-type links and no كل المنتجات in the old sidebar', function () {
    p3Audience('off');
    $labels = collect(NavigationSnapshot::of($this->admin))->flatMap(fn (array $group): array => array_column($group['items'], 'label'));

    expect($labels->all())->toContain('المنتجات المُصنعة', 'المواد الخام', 'المنتجات الاستهلاكية')->not->toContain('كل المنتجات');
});

it('sends an old-UI user who opens كل المنتجات straight to the panel home', function () {
    p3Audience('off');
    actingAs($this->admin);

    get(AllProducts::getUrl())->assertRedirect(url('/admin'));
});

it('shows كل المنتجات in the sidebar only to a user who can open a product screen', function () {
    p3Audience('everyone');

    $labels = fn (User $user): array => collect(NavigationSnapshot::of($user))->flatMap(fn (array $group): array => array_column($group['items'], 'label'))->all();

    expect($labels(p3User(['view_products'])))->toContain('كل المنتجات')
        ->and($labels(p3User(['view_orders'])))->not->toContain('كل المنتجات');
});
