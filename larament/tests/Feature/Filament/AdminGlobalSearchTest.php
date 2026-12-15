<?php

use App\Enums\OptionalFeature;
use App\Enums\SettingKey;
use App\Filament\Resources\Customers\CustomerResource;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Search\AdminGlobalSearchProvider;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductBarcode;
use App\Models\PurchaseInvoice;
use App\Models\Supplier;
use App\Models\User;
use App\Modules\BusinessType;
use App\Services\FeatureService;
use App\Services\SettingsService;
use App\Support\AdminUi;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Filament\GlobalSearch\GlobalSearchResult;
use Filament\GlobalSearch\GlobalSearchResults;
use Filament\GlobalSearch\Providers\DefaultGlobalSearchProvider;
use Filament\Livewire\GlobalSearch;
use Tests\Support\NavigationSnapshot;

use function Pest\Laravel\actingAs;
use function Pest\Livewire\livewire;

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    NavigationSnapshot::enableEverything();
    $this->admin = User::factory()->admin()->create();
});

function searchAudience(string $audience): void
{
    app(SettingsService::class)->set(SettingKey::ADMIN_UI_AUDIENCE->value, $audience);
    AdminUi::flush();
}

/** @return array<string, list<GlobalSearchResult>> */
function searchFor(string $term): array
{
    /** @var GlobalSearchResults $results */
    $results = Filament::getGlobalSearchProvider()->getResults($term);

    return $results->getCategories()->map(fn ($hits) => array_values((array) $hits))->all();
}

function titles(array $hits): array
{
    return array_map(fn (GlobalSearchResult $hit): string => (string) $hit->title, $hits);
}

it('uses the panel provider that falls back to Filament for the old UI', function () {
    expect(Filament::getGlobalSearchProvider())->toBeInstanceOf(AdminGlobalSearchProvider::class);
});

it('returns exactly what Filament does while the new UI is off', function () {
    $customer = Customer::factory()->create(['name' => 'زبون القاهرة', 'phone' => '01012345678']);
    Product::factory()->create(['name' => 'منتج القاهرة', 'type' => 'consumable']);
    searchAudience('off');
    actingAs($this->admin);

    $mine = Filament::getGlobalSearchProvider()->getResults('القاهرة');
    $filament = (new DefaultGlobalSearchProvider)->getResults('القاهرة');

    expect($mine->getCategories()->keys()->all())->toBe($filament->getCategories()->keys()->all())
        ->and($mine->getCategories()->has('العملاء'))->toBeFalse()
        ->and($customer->exists)->toBeTrue();
});

it('searches customers, suppliers, categories, users and orders in the new UI', function () {
    $customer = Customer::factory()->create(['name' => 'سمير الكبير', 'phone' => '01099887766']);
    Supplier::factory()->create(['name' => 'مورد الكبير', 'phone' => '01100000000']);
    Category::factory()->create(['name' => 'فئة الكبير']);
    User::factory()->create(['name' => 'موظف الكبير', 'email' => 'kabir@example.com']);
    Order::factory()->create(['order_number' => 7788, 'customer_id' => $customer->id]);
    searchAudience('everyone');
    actingAs($this->admin);

    $byName = searchFor('الكبير');
    expect(titles($byName['العملاء']))->toBe(['سمير الكبير'])
        ->and(titles($byName['الموردون']))->toBe(['مورد الكبير'])
        ->and(titles($byName['الفئات']))->toBe(['فئة الكبير'])
        ->and(titles($byName['المستخدمون']))->toBe(['موظف الكبير']);

    expect(titles(searchFor('01099887766')['العملاء']))->toBe(['سمير الكبير'])
        ->and(titles(searchFor('kabir@example')['المستخدمون']))->toBe(['موظف الكبير']);

    $orders = searchFor('7788')['الطلبات'];
    expect(titles($orders))->toBe(['طلب رقم 7788'])
        ->and($orders[0]->url)->toBe(OrderResource::getUrl('view', ['record' => Order::query()->where('order_number', 7788)->first()]))
        ->and($orders[0]->details)->toHaveKey('العميل', 'سمير الكبير');
});

it('links each hit to a page that opens', function () {
    $customer = Customer::factory()->create(['name' => 'عميل الرابط']);
    searchAudience('everyone');
    actingAs($this->admin);

    $hit = searchFor('عميل الرابط')['العملاء'][0];
    expect($hit->url)->toBe(CustomerResource::getUrl('view', ['record' => $customer]));

    $this->get($hit->url)->assertOk();
});

it('searches products of every type with their own pages', function () {
    $category = Category::factory()->create(['name' => 'فئة المنتجات']);
    $manufactured = Product::factory()->create(['name' => 'سلعة أولى', 'type' => 'manufactured', 'category_id' => $category->id]);
    $raw = Product::factory()->create(['name' => 'سلعة ثانية', 'type' => 'raw_material', 'category_id' => $category->id]);
    $consumable = Product::factory()->create(['name' => 'سلعة ثالثة', 'type' => 'consumable', 'category_id' => $category->id]);
    searchAudience('everyone');
    actingAs($this->admin);

    $hits = searchFor('سلعة')['المنتجات'];

    expect(titles($hits))->toEqualCanonicalizing(['سلعة أولى', 'سلعة ثانية', 'سلعة ثالثة']);

    $urls = collect($hits)->mapWithKeys(fn (GlobalSearchResult $hit): array => [(string) $hit->title => $hit->url])->all();
    expect($urls['سلعة أولى'])->toContain("/{$manufactured->id}")
        ->and($urls['سلعة ثانية'])->toContain("/{$raw->id}")
        ->and($urls['سلعة ثالثة'])->toContain("/{$consumable->id}");

    foreach ($hits as $hit) {
        $this->get($hit->url)->assertOk();
        expect($hit->details)->toHaveKey('الفئة', 'فئة المنتجات');
    }
});

it('searches product barcodes only while the barcode feature is on', function () {
    $product = Product::factory()->create(['name' => 'صنف بباركود', 'type' => 'consumable', 'barcode' => '6221234567890']);
    ProductBarcode::query()->create(['product_id' => $product->id, 'barcode' => 'ALT-5555', 'is_primary' => false]);
    searchAudience('everyone');
    actingAs($this->admin);

    app(FeatureService::class)->updateFeatures([OptionalFeature::PRODUCT_BARCODES->value => false]);
    expect(searchFor('6221234567890'))->not->toHaveKey('المنتجات')
        ->and(titles(searchFor('بباركود')['المنتجات']))->toBe(['صنف بباركود'])
        ->and(searchFor('بباركود')['المنتجات'][0]->details)->not->toHaveKey('الباركود');

    app(FeatureService::class)->updateFeatures([OptionalFeature::PRODUCT_BARCODES->value => true]);
    expect(titles(searchFor('6221234567890')['المنتجات']))->toBe(['صنف بباركود'])
        ->and(titles(searchFor('ALT-5555')['المنتجات']))->toBe(['صنف بباركود'])
        ->and(searchFor('6221234567890')['المنتجات'][0]->details)->toHaveKey('الباركود', '6221234567890');
});

it('searches purchase invoices by number', function () {
    $supplier = Supplier::factory()->create(['name' => 'مورد الفواتير']);
    $invoice = PurchaseInvoice::factory()->create(['supplier_id' => $supplier->id]);
    searchAudience('everyone');
    actingAs($this->admin);

    $hits = searchFor((string) $invoice->id)['فواتير الشراء'];
    expect(titles($hits))->toBe(['فاتورة شراء رقم '.$invoice->id])
        ->and($hits[0]->details)->toHaveKey('المورد', 'مورد الفواتير');
    $this->get($hits[0]->url)->assertOk();
});

it('limits the hits per category', function () {
    Customer::factory()->count(12)->create(['name' => 'عميل متكرر']);
    searchAudience('everyone');
    actingAs($this->admin);

    expect(searchFor('عميل متكرر')['العملاء'])->toHaveCount(AdminGlobalSearchProvider::LIMIT);
});

it('never shows cost or profit in the details, even to a user who may see profit', function () {
    Product::factory()->create(['name' => 'صنف مكلف', 'type' => 'consumable', 'cost' => 87.65]);
    $order = Order::factory()->create(['order_number' => 4321, 'profit' => 765.43]);
    searchAudience('everyone');
    actingAs($this->admin);
    expect($this->admin->can('view_profit'))->toBeTrue();

    $json = json_encode(searchFor('صنف مكلف') + searchFor('4321'), JSON_UNESCAPED_UNICODE);

    expect($json)->not->toContain('87.65')->not->toContain('765.43')
        ->not->toContain('التكلفة')->not->toContain('الربح')
        ->and($order->exists)->toBeTrue();
});

it('returns only what the user may open', function () {
    Customer::factory()->create(['name' => 'عميل الصلاحيات']);
    Supplier::factory()->create(['name' => 'مورد الصلاحيات']);
    searchAudience('everyone');

    $limited = User::factory()->create();
    $limited->syncRoles([]);
    $limited->givePermissionTo(['access_admin_panel', 'view_customers']);
    actingAs($limited);

    $results = searchFor('الصلاحيات');
    expect(array_keys($results))->toBe(['العملاء']);

    $nobody = User::factory()->create();
    $nobody->syncRoles([]);
    $nobody->givePermissionTo(['access_admin_panel']);
    actingAs($nobody);
    expect(searchFor('الصلاحيات'))->toBe([]);
});

it('hides the vendor account and respects module gating', function () {
    $vendor = User::factory()->vendor()->create(['name' => 'حساب الدعم المخفي']);
    searchAudience('everyone');
    actingAs($this->admin);

    expect(searchFor('المخفي'))->toBe([]);

    // The vendor sees users like anyone else, but still never itself.
    actingAs($vendor);
    expect(searchFor('المخفي'))->toBe([]);

    // A shop without the manufacturing module cannot open manufactured products, so none are offered.
    app(FeatureService::class)->setBusinessType(BusinessType::FASHION);
    Product::factory()->create(['name' => 'مصنع مخفي', 'type' => 'manufactured']);
    $consumable = Product::factory()->create(['name' => 'مصنع ظاهر', 'type' => 'consumable']);
    actingAs($this->admin);

    expect(searchFor('مصنع مخفي'))->toBe([])
        ->and(titles(searchFor('مصنع ظاهر')['المنتجات']))->toBe(['مصنع ظاهر'])
        ->and($consumable->exists)->toBeTrue();
});

it('shows the search box in both UIs', function () {
    actingAs($this->admin);

    foreach (['off', 'everyone'] as $audience) {
        searchAudience($audience);
        $this->followingRedirects()->get('/admin')->assertOk()->assertSee('fi-global-search', false);
    }
});

it('renders the hits in the global search component only in the new UI', function () {
    Customer::factory()->create(['name' => 'عميل الواجهة']);
    actingAs($this->admin);

    searchAudience('off');
    livewire(GlobalSearch::class)
        ->set('search', 'عميل الواجهة')
        ->assertDontSee('العملاء');

    searchAudience('everyone');
    livewire(GlobalSearch::class)
        ->set('search', 'عميل الواجهة')
        ->assertSee('العملاء')
        ->assertSee('/admin/customers/', false);
});
