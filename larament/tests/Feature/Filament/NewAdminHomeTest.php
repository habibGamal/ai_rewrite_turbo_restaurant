<?php

use App\Enums\OrderStatus;
use App\Enums\SettingKey;
use App\Filament\Home\AdminHome;
use App\Filament\Navigation\NewAdminNavigation;
use App\Filament\Navigation\ReportCatalog;
use App\Filament\Pages\HomePage;
use App\Filament\Pages\Reports\CurrentShiftReport;
use App\Filament\Pages\ReportsHub;
use App\Models\InventoryItem;
use App\Models\Order;
use App\Models\Product;
use App\Models\Shift;
use App\Models\User;
use App\Modules\BusinessType;
use App\Modules\Module;
use App\Modules\WebOrders\Models\WebsiteSyncItem;
use App\Services\FeatureService;
use App\Services\SettingsService;
use App\Support\AdminUi;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Tests\Support\NavigationSnapshot;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    NavigationSnapshot::enableEverything();
    $this->admin = User::factory()->admin()->create();
});

function homeAudience(string $audience): void
{
    app(SettingsService::class)->set(SettingKey::ADMIN_UI_AUDIENCE->value, $audience);
    AdminUi::flush();
}

/** A panel user holding exactly these permissions and no role. */
function panelUser(array $permissions): User
{
    $user = User::factory()->create();
    $user->syncRoles([]);
    $user->syncPermissions(['access_admin_panel', ...$permissions]);

    return $user->fresh();
}

function homeUrl(): string
{
    return HomePage::getUrl();
}

// --- Home redirect ---------------------------------------------------------

it('sends new-UI users from /admin to the home page', function () {
    homeAudience('everyone');
    actingAs($this->admin);

    get('/admin')->assertRedirect(homeUrl());
});

it('keeps the old redirect for old-UI users', function () {
    homeAudience('off');
    actingAs($this->admin);

    $response = get('/admin');
    $response->assertRedirect();

    expect($response->headers->get('Location'))->not->toBe(homeUrl());
});

it('lets a user who opted out of the new UI keep the old redirect', function () {
    homeAudience('everyone');
    AdminUi::setPrefersOld($this->admin, true);
    actingAs($this->admin->fresh());

    expect(get('/admin')->headers->get('Location'))->not->toBe(homeUrl());
});

it('sends an old-UI user who opens the home or reports URL straight to the panel home', function () {
    homeAudience('off');
    actingAs($this->admin);

    get(homeUrl())->assertRedirect(url('/admin'));
    get(ReportsHub::getUrl())->assertRedirect(url('/admin'));
});

it('opens the home and reports pages for new-UI users', function () {
    homeAudience('everyone');
    actingAs($this->admin);

    get(homeUrl())->assertOk()->assertSee('الرئيسية')->assertSee('اختصارات');
    get(ReportsHub::getUrl())->assertOk()->assertSee('ابحث عن تقرير');
});

// --- Sidebar ---------------------------------------------------------------

it('puts الرئيسية first in the new sidebar and never in the old one', function () {
    homeAudience('everyone');
    $new = NavigationSnapshot::of($this->admin);
    $first = $new[0]['items'][0];

    expect($new[0]['group'])->toBeNull()
        ->and($first['label'])->toBe('الرئيسية')
        ->and($first['url'])->toBe(homeUrl());

    homeAudience('off');
    $old = collect(NavigationSnapshot::of($this->admin))->flatMap(fn (array $group): array => $group['items']);

    expect($old->pluck('label')->all())->not->toContain('الرئيسية', 'كل التقارير')
        ->and($old->pluck('url')->all())->not->toContain(homeUrl(), ReportsHub::getUrl());
});

it('keeps only the hub link in the new التقارير group and hides every report link', function () {
    homeAudience('everyone');
    $vendor = User::factory()->vendor()->create();

    $reports = collect(NavigationSnapshot::of($vendor))->firstWhere('group', 'التقارير');

    expect(array_column($reports['items'], 'label'))->toBe(['كل التقارير']);

    // The report pages and their routes stay.
    actingAs($this->admin);
    get(CurrentShiftReport::getUrl())->assertOk();
});

it('shows the old report links unchanged in the old UI', function () {
    homeAudience('off');

    $reports = collect(NavigationSnapshot::of($this->admin))->firstWhere('group', 'التقارير');

    expect(count($reports['items']))->toBeGreaterThan(10)
        ->and(array_column($reports['items'], 'label'))->toContain('تقرير اليوم')->not->toContain('كل التقارير');
});

it('hides the hub link from a user with no reports', function () {
    homeAudience('everyone');
    $user = panelUser(['view_orders']);

    $labels = collect(NavigationSnapshot::of($user))->flatMap(fn (array $group): array => array_column($group['items'], 'label'));

    expect($labels->all())->toContain('الرئيسية')->not->toContain('كل التقارير');
});

it('maps every report to a hub topic', function () {
    $catalogued = collect(ReportCatalog::topics())->flatMap(fn (array $reports): array => array_keys($reports))->all();
    $reportClasses = collect(NewAdminNavigation::map())
        ->filter(fn (array $entry, string $class): bool => $entry['group'] === NewAdminNavigation::GROUP_REPORTS && $class !== ReportsHub::class)
        ->keys()->all();

    expect($catalogued)->toEqualCanonicalizing($reportClasses);

    foreach ($catalogued as $class) {
        expect(class_exists($class))->toBeTrue("{$class} does not exist");
    }
});

// --- Reports hub -----------------------------------------------------------

it('lists the reports of four topics for an admin', function () {
    homeAudience('everyone');
    actingAs($this->admin);

    $topics = collect(ReportCatalog::forUser())->pluck('topic')->all();

    expect($topics)->toBe(['المبيعات', 'المال', 'المخزون', 'الفريق']);

    get(ReportsHub::getUrl())->assertOk()
        ->assertSee('اليوم')->assertSee('فترة الورديات')->assertSee('المصروفات والإيرادات')
        ->assertSee(CurrentShiftReport::getUrl(), false);
});

it('shows only the reports the user can open', function () {
    homeAudience('everyone');
    $user = panelUser(['view_stock_report', 'view_current_shift_report']);
    actingAs($user);

    $cards = collect(ReportCatalog::forUser())->flatMap(fn (array $topic): array => $topic['cards']);

    expect($cards->pluck('label')->all())->toEqualCanonicalizing(['اليوم', 'المخزون']);

    get(ReportsHub::getUrl())->assertOk()
        ->assertSee('اليوم')->assertSee('المخزون')
        ->assertDontSee('فترة الورديات')->assertDontSee('عمولات الكاشير');
});

it('leaves out reports of a module or feature that is off', function () {
    homeAudience('everyone');
    actingAs($this->admin);

    $labels = fn (): array => collect(ReportCatalog::forUser())->flatMap(fn (array $t): array => array_column($t['cards'], 'label'))->all();

    expect($labels())->toContain('طلبات الويب', 'أداء المطبخ', 'أداء السائقين');

    app(FeatureService::class)->setBusinessType(BusinessType::FASHION);
    app(FeatureService::class)->setModules([Module::RETAIL->value]);

    expect($labels())->not->toContain('طلبات الويب')->not->toContain('أداء المطبخ')->not->toContain('أداء السائقين');
});

it('shows an empty state to a user without any report', function () {
    homeAudience('everyone');
    actingAs(panelUser(['view_orders']));

    expect(ReportCatalog::forUser())->toBe([]);

    get(ReportsHub::getUrl())->assertOk()->assertSee('لا توجد تقارير متاحة لك')->assertDontSee('ابحث عن تقرير');
});

it('renders the search box and a filter per card for the client side search', function () {
    homeAudience('everyone');
    actingAs($this->admin);

    get(ReportsHub::getUrl())->assertOk()
        ->assertSee('x-model="query"', false)
        ->assertSee('matches(', false)
        ->assertSee('لا توجد نتائج');
});

// --- Home content ----------------------------------------------------------

it('shows the no-open-shift alert and no numbers without a shift', function () {
    homeAudience('everyone');
    actingAs($this->admin);

    expect(array_column(AdminHome::alerts(false), 'key'))->toContain('no-shift');

    get(homeUrl())->assertOk()->assertSee('لا توجد وردية مفتوحة');
});

it('shows the open shift and today numbers, and profit only with view_profit', function () {
    homeAudience('everyone');
    $shift = Shift::factory()->active()->create();
    Order::factory()->create(['shift_id' => $shift->id, 'status' => OrderStatus::COMPLETED, 'total' => 250, 'profit' => 90]);

    actingAs($this->admin);
    get(homeUrl())->assertOk()
        ->assertSee('وردية مفتوحة')->assertSee('المبيعات')->assertSee('250.00')
        ->assertSee('الأرباح')->assertSee('90.00');

    $noProfit = panelUser(['view_current_shift_report']);
    actingAs($noProfit);
    get(homeUrl())->assertOk()
        ->assertSee('250.00')->assertDontSee('الأرباح')->assertDontSee('90.00');
});

it('hides the day numbers from a user who cannot open the day report', function () {
    homeAudience('everyone');
    $shift = Shift::factory()->active()->create();
    Order::factory()->create(['shift_id' => $shift->id, 'status' => OrderStatus::COMPLETED, 'total' => 250, 'profit' => 90]);

    actingAs(panelUser(['view_orders']));

    get(homeUrl())->assertOk()->assertSee('وردية مفتوحة')->assertDontSee('250.00')->assertDontSee('الأرباح');
});

it('alerts about low stock only to users who can open the stock balances', function () {
    homeAudience('everyone');
    $product = Product::factory()->create(['min_stock' => 10]);
    InventoryItem::query()->where('product_id', $product->id)->delete();
    InventoryItem::create(['product_id' => $product->id, 'warehouse_id' => null, 'quantity' => 2]);

    actingAs($this->admin);
    expect(array_column(AdminHome::alerts(true), 'key'))->toContain('low-stock');

    actingAs(panelUser(['view_orders']));
    expect(array_column(AdminHome::alerts(true), 'key'))->not->toContain('low-stock');
});

it('alerts about failed website updates only while web orders is on and the user can open its report', function () {
    homeAudience('everyone');
    WebsiteSyncItem::create(['kind' => WebsiteSyncItem::KIND_STATUS, 'payload' => [], 'state' => WebsiteSyncItem::STATE_FAILED, 'attempts' => 3]);
    WebsiteSyncItem::create(['kind' => WebsiteSyncItem::KIND_STATUS, 'payload' => [], 'state' => WebsiteSyncItem::STATE_SENT, 'attempts' => 1]);

    actingAs($this->admin);
    $alert = collect(AdminHome::alerts(true))->firstWhere('key', 'website-sync');
    expect($alert['message'])->toContain('1')->and($alert['url'])->not->toBeNull();

    actingAs(panelUser(['view_orders']));
    expect(array_column(AdminHome::alerts(true), 'key'))->not->toContain('website-sync');

    actingAs($this->admin);
    app(FeatureService::class)->setModules([Module::RETAIL->value]);
    expect(array_column(AdminHome::alerts(true), 'key'))->not->toContain('website-sync');
});

it('shows the eight shortcut tiles to an admin', function () {
    homeAudience('everyone');
    actingAs($this->admin);

    expect(array_column(AdminHome::tiles(), 'label'))->toBe([
        'تقرير اليوم', 'الطلبات', 'إضافة منتج', 'فاتورة شراء جديدة', 'الجرد', 'مصروفات الورديات', 'العملاء', 'كل التقارير',
    ]);

    get(homeUrl())->assertOk()->assertSee('فاتورة شراء جديدة')->assertSee('مصروفات الورديات');
});

it('shows only the tiles the user can open', function () {
    homeAudience('everyone');
    actingAs(panelUser(['view_orders', 'view_customers']));

    expect(array_column(AdminHome::tiles(), 'label'))->toBe(['الطلبات', 'العملاء']);

    actingAs(panelUser(['view_current_shift_report', 'view_stock_report']));
    expect(array_column(AdminHome::tiles(), 'label'))->toBe(['تقرير اليوم', 'كل التقارير']);
});

// --- Seed in the head ------------------------------------------------------

it('seeds the collapsed groups in the head, before the sidebar, for new-UI users only', function () {
    actingAs($this->admin);

    homeAudience('everyone');
    $html = get(homeUrl())->assertOk()->getContent();
    $head = substr($html, 0, strpos($html, '</head>'));

    expect($head)->toContain('adminUiNavSeed')->toContain('filament:sidebar:collapsed_groups')
        ->and(substr_count($html, 'adminUiNavSeed'))->toBe(substr_count($head, 'adminUiNavSeed'));

    homeAudience('off');
    $old = get('/admin/current-shift-report')->assertOk()->getContent();
    expect($old)->not->toContain('adminUiNavSeed');
});
