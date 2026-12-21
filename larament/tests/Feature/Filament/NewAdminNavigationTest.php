<?php

use App\Enums\SettingKey;
use App\Filament\Navigation\NewAdminNavigation;
use App\Filament\Navigation\ReportCatalog;
use App\Filament\Pages\AllProducts;
use App\Filament\Pages\HomePage;
use App\Filament\Pages\Reports\StockReport;
use App\Filament\Pages\ReportsHub;
use App\Filament\Resources\Orders\OrderResource;
use App\Models\User;
use App\Modules\BusinessType;
use App\Services\FeatureService;
use App\Services\SettingsService;
use App\Support\AdminUi;
use Database\Seeders\RolesAndPermissionsSeeder;
use Devletes\FilamentPinnableNavigation\Livewire\PinnableSidebar;
use Devletes\FilamentPinnableNavigation\Support\Navigation\NavigationKeyResolver;
use Devletes\FilamentPinnableNavigation\Support\Navigation\PanelNavigationBuilder;
use Tests\Support\NavigationSnapshot;

use function Pest\Laravel\actingAs;
use function Pest\Livewire\livewire;

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    NavigationSnapshot::enableEverything();
    $this->admin = User::factory()->admin()->create();
    $this->vendor = User::factory()->vendor()->create();
});

function setNavAudience(string $audience): void
{
    app(SettingsService::class)->set(SettingKey::ADMIN_UI_AUDIENCE->value, $audience);
    AdminUi::flush();
}

/** @return array<string, array{group: ?string, label: string, sort: ?int, url: ?string}> keyed by item key */
function navItemsByKey(array $snapshot): array
{
    $items = [];
    foreach ($snapshot as $group) {
        foreach ($group['items'] as $item) {
            $items[$item['key']] = ['group' => $group['group']] + $item;
        }
    }

    return $items;
}

/**
 * What the new sidebar holds, given the old one: the report links are replaced by the hub
 * (phase 2) and «الرئيسية» comes first. Nothing else is added or dropped.
 *
 * @param  array<string, mixed>  $old
 * @return list<string>
 */
function expectedNewKeys(array $old): array
{
    $classes = NewAdminNavigation::keyedClasses();
    $isHidden = fn (string $key): bool => isset($classes[$key]) && (NewAdminNavigation::entry($classes[$key])['hidden'] ?? false);
    $keys = array_values(array_filter(array_keys($old), fn (string $key): bool => ! $isHidden($key)));

    $hiddenReports = array_filter(array_keys($old), fn (string $key): bool => $isHidden($key) && NewAdminNavigation::entry($classes[$key])['group'] === NewAdminNavigation::GROUP_REPORTS);

    if ($hiddenReports !== []) {
        $keys[] = 'page:'.str_replace('\\', '', ReportsHub::class);
    }

    // «كل المنتجات» stands in for the per-type product links, for whoever could open any of them.
    $perTypeProducts = array_values(array_filter(array_keys($old), fn (string $key): bool => str_ends_with($key, 'ProductResource')));

    if ($perTypeProducts !== []) {
        $keys[] = 'page:'.str_replace('\\', '', AllProducts::class);
    }

    $keys[] = 'page:'.str_replace('\\', '', HomePage::class);

    return $keys;
}

function navGroupLabels(array $snapshot): array
{
    return array_values(array_filter(array_map(fn (array $group): ?string => $group['group'], $snapshot)));
}

it('keeps the old navigation byte for byte for users who are not on the new UI', function () {
    $fixture = json_decode(file_get_contents(base_path('tests/fixtures/admin-navigation-old.json')), true);
    $strip = fn (array $snapshot): array => array_map(fn (array $group): array => [
        'group' => $group['group'],
        'items' => array_map(fn (array $item): array => ['key' => $item['key'], 'label' => $item['label'], 'sort' => $item['sort']], $group['items']),
    ], $snapshot);

    // New UI on for the vendor only: the admin keeps today's navigation.
    setNavAudience('vendor');
    expect($strip(NavigationSnapshot::of($this->admin)))->toBe($fixture['admin']);

    // The vendor opted out: also today's navigation.
    AdminUi::setPrefersOld($this->vendor, true);
    expect($strip(NavigationSnapshot::of($this->vendor->fresh())))->toBe($fixture['vendor']);
});

it('shows the new groups in the agreed order, without إدارة groups', function () {
    setNavAudience('everyone');

    $labels = navGroupLabels(NavigationSnapshot::of($this->vendor));

    expect($labels)->toBe([
        'المبيعات', 'المنتجات', 'المشتريات', 'المخزون والتصنيع', 'المال',
        'التقارير', 'إعدادات التشغيل', 'النظام', 'الدعم الفني',
    ]);

    foreach ($labels as $label) {
        expect(str_starts_with($label, 'إدارة'))->toBeFalse();
    }
});

it('puts every screen of the old navigation in the new one exactly once and adds none', function () {
    setNavAudience('off');
    $old = navItemsByKey(NavigationSnapshot::of($this->vendor));
    setNavAudience('everyone');
    $new = navItemsByKey(NavigationSnapshot::of($this->vendor));

    expect(array_keys($new))->toEqualCanonicalizing(expectedNewKeys($old));

    foreach ($new as $key => $item) {
        if (isset($old[$key])) {
            expect($item['url'])->toBe($old[$key]['url']);
        }
    }
});

it('maps every screen that has a menu entry, so none keeps an old إدارة group', function () {
    setNavAudience('everyone');

    foreach (NavigationSnapshot::of($this->vendor) as $group) {
        expect((string) $group['group'])->not->toStartWith('إدارة');
    }

    // «الرئيسية» is the one screen without a group and so not in the map.
    $classes = NewAdminNavigation::keyedClasses();
    foreach (navItemsByKey(NavigationSnapshot::of($this->vendor)) as $key => $item) {
        if ($key !== 'page:'.str_replace('\\', '', HomePage::class)) {
            expect($classes)->toHaveKey($key);
        }
    }
});

it('uses the agreed labels and positions', function () {
    setNavAudience('everyone');
    $items = navItemsByKey(NavigationSnapshot::of($this->vendor));
    $byGroup = [];
    foreach ($items as $item) {
        $byGroup[$item['group']][] = $item['label'];
    }

    expect($byGroup['المبيعات'])->toBe(['الطلبات', 'المرتجعات', 'العملاء', 'حسابات الشركات', 'البائعون الخارجيون', 'مستحقات البائعين الخارجيين'])
        ->and($byGroup['المنتجات'])->toBe(['كل المنتجات', 'الموديلات', 'الفئات', 'تصميمات الملصقات'])
        ->and($byGroup['المشتريات'])->toBe(['فواتير الشراء', 'مرتجعات الشراء', 'الموردون'])
        ->and($byGroup['المخزون والتصنيع'])->toBe(['أرصدة المخزون', 'أذون الصرف', 'أذون التحويل', 'الجرد', 'التالف', 'أوامر التصنيع', 'وصفات التصنيع', 'المخازن'])
        ->and($byGroup['المال'])->toHaveCount(4)->and($byGroup['المال'][1])->toBe('المصروفات')
        ->and($byGroup['إعدادات التشغيل'])->toBe(['أنواع الطلبات', 'طرق الدفع', 'الطابعات', 'منافذ البيع', 'أجهزة الكابتن', 'محطات المطبخ', 'أنواع الطاولات', 'السائقون', 'المناطق', 'المعدات', 'قواعد الضرائب'])
        ->and($byGroup['النظام'])->toBe(['المستخدمون', 'الأدوار والصلاحيات', 'الإعدادات', 'ربط المنصة', 'المساعد الذكي', 'سجل المساعد الذكي', 'سجل التعديلات', 'رفع ملف Excel / JSON'])
        ->and($byGroup['الدعم الفني'])->toBe(['لوحة الدعم الفني', 'معالج الإعداد', 'استيراد سجل الطلبات القديم', 'تقسيم الورديات ونقل الطلبات', 'النسخ الاحتياطي السحابي']);
});

it('gives the reports short Arabic names on the hub', function () {
    setNavAudience('everyone');
    actingAs($this->vendor);
    $reports = collect(ReportCatalog::forUser())->flatMap(fn (array $topic): array => array_column($topic['cards'], 'label'))->all();

    expect($reports)->toContain('اليوم', 'فترة الورديات', 'مقارنة الأيام والفترات', 'طلبات الويب', 'المصروفات والإيرادات');

    foreach ($reports as $label) {
        expect($label)->not->toStartWith('تقرير')->not->toContain('شفت')->not->toContain('أوردر');
    }
});

it('hides the technical support group from a non-vendor admin and shows it last to the vendor', function () {
    setNavAudience('everyone');

    expect(navGroupLabels(NavigationSnapshot::of($this->admin)))->not->toContain('الدعم الفني');

    $vendorLabels = navGroupLabels(NavigationSnapshot::of($this->vendor));
    expect(end($vendorLabels))->toBe('الدعم الفني');
});

it('never shows a screen in the new UI that the same user could not open in the old one', function () {
    $users = [
        'admin' => $this->admin,
        'viewer' => User::factory()->viewer()->create(),
        'cashier' => User::factory()->cashier()->create(),
    ];

    foreach ([null, BusinessType::FASHION] as $type) {
        if ($type !== null) {
            app(FeatureService::class)->setBusinessType($type);
        }

        foreach ($users as $user) {
            setNavAudience('off');
            $old = navItemsByKey(NavigationSnapshot::of($user));
            setNavAudience('everyone');
            $new = navItemsByKey(NavigationSnapshot::of($user));

            expect(array_keys($new))->toEqualCanonicalizing(expectedNewKeys($old));
        }
    }
});

it('shows no restaurant words in the new navigation of a shop', function () {
    app(FeatureService::class)->setBusinessType(BusinessType::FASHION);
    setNavAudience('everyone');

    $text = collect(NavigationSnapshot::of($this->vendor))
        ->flatMap(fn (array $group): array => [$group['group'], ...array_column($group['items'], 'label')])
        ->implode(' ');

    foreach (['مطعم', 'مطبخ', 'طاولة', 'طاولات', 'صالة', 'ترابيزة', 'ترمينال', 'طرفية'] as $word) {
        expect($text)->not->toContain($word);
    }
});

it('renders the new groups with icons, only the first one open', function () {
    setNavAudience('everyone');
    actingAs($this->admin);

    $groups = app(PanelNavigationBuilder::class)
        ->build(filament()->getPanel('admin'), $this->admin);
    $labelled = array_values(array_filter($groups, fn ($group): bool => filled($group->getLabel())));

    expect($labelled[0]->getLabel())->toBe('المبيعات')
        ->and($labelled[0]->isCollapsed())->toBeFalse();

    foreach ($labelled as $index => $group) {
        expect($group->getIcon())->not->toBeNull()->and($group->isCollapsible())->toBeTrue();
        if ($index > 0) {
            expect($group->isCollapsed())->toBeTrue();
        }
    }
});

it('keeps pinning working in the new UI and survives switching back', function () {
    setNavAudience('everyone');
    actingAs($this->admin);
    $key = app(NavigationKeyResolver::class)->forResource(OrderResource::class);

    livewire(PinnableSidebar::class)->call('togglePin', $key)->assertSee('المثبتة')->assertSee('المبيعات');

    AdminUi::setPrefersOld($this->admin, true);
    actingAs($this->admin->fresh());
    livewire(PinnableSidebar::class)->assertSee('المثبتة')->assertSee('إدارة المبيعات');
});

it('renders the collapse controls in both UIs and the default-collapsed seed only in the new one', function () {
    actingAs($this->admin);
    setNavAudience('off');
    $this->followingRedirects()->get('/admin')->assertOk()
        ->assertSee('طي الكل')->assertSee('توسيع الكل')->assertDontSee('adminUiNavSeed');

    setNavAudience('everyone');
    $this->followingRedirects()->get('/admin')->assertOk()
        ->assertSee('طي الكل')->assertSee('توسيع الكل')->assertSee('adminUiNavSeed');
});

it('seeds every group but the first as collapsed', function () {
    expect(NewAdminNavigation::collapsedByDefault())->toBe([
        'المنتجات', 'المشتريات', 'المخزون والتصنيع', 'المال', 'التقارير', 'إعدادات التشغيل', 'النظام', 'الدعم الفني',
    ]);
});

it('names only real screens in the map', function () {
    foreach (array_keys(NewAdminNavigation::map()) as $class) {
        expect(class_exists($class))->toBeTrue("{$class} does not exist");
    }
});

it('lets a report behind the hub be pinned from its page and shows it in the pinned group', function () {
    setNavAudience('everyone');
    actingAs($this->admin);
    $panel = filament()->getPanel('admin');
    $resolver = app(NavigationKeyResolver::class);
    $builder = app(PanelNavigationBuilder::class);
    $key = $resolver->forPage(StockReport::class);

    // The page-header pin button finds the report even though the sidebar hides it.
    $item = $builder->findItemByKey($panel, $this->admin, $key);
    expect($item)->not->toBeNull()
        ->and($item->getExtraAttributeBag()->get('data-pinnable'))->toBe('1');

    $keysIn = function (array $groups, bool $pinned): array {
        $keys = [];
        foreach ($groups as $group) {
            foreach ($group->getItems() as $navItem) {
                $attributes = $navItem->getExtraAttributes();
                if (($attributes['data-pinned-clone'] ?? '0') === ($pinned ? '1' : '0')) {
                    $keys[] = $attributes['data-navigation-key'] ?? null;
                }
            }
        }

        return $keys;
    };

    // Not pinned: not in the sidebar at all.
    expect($keysIn($builder->build($panel, $this->admin), false))->not->toContain($key)
        ->and($keysIn($builder->build($panel, $this->admin), true))->not->toContain($key);

    livewire(PinnableSidebar::class)->call('togglePin', $key);

    // Pinned: shown in the pinned group only, still not back in «التقارير».
    $groups = $builder->build($panel, $this->admin);
    expect($keysIn($groups, true))->toContain($key)
        ->and($keysIn($groups, false))->not->toContain($key);
});
