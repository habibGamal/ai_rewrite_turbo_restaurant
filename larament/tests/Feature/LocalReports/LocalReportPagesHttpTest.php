<?php

use App\Enums\OptionalFeature;
use App\Filament\Pages\Reports\CashierPerformanceDetails;
use App\Models\Product;
use App\Models\Shift;
use App\Models\User;
use App\Services\FeatureService;
use App\Support\LocalReports\LocalReportWindow;
use Filament\Pages\Dashboard\Concerns\HasFilters;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Livewire\ComponentHookRegistry;
use Symfony\Component\Finder\Finder;

/*
 * Real HTTP requests (not Livewire::test) so the test exercises the same
 * boot order as production: the clamp hook must be wired when Livewire
 * boots, which an in-process Livewire::test can hide.
 */

uses(RefreshDatabase::class);

beforeEach(function () {
    Carbon::setTestNow('2026-12-22 02:00:00');
    config(['app.url' => 'https://shop.turbosoftspace.com', 'app.external_url' => 'https://shop.turbosoftspace.com']);
    $this->actingAs(User::factory()->admin()->create());
    app(FeatureService::class)->enable(OptionalFeature::LOCAL_REPORTS_CURRENT_MONTH);
    LocalReportWindow::flush();
});

afterEach(fn () => Carbon::setTestNow());

/** @return list<class-string> */
function reportPagesWithFilters(): array
{
    $pages = [];
    foreach (Finder::create()->files()->in([app_path('Filament/Pages/Reports'), ...glob(app_path('Modules/*/Filament/Pages/Reports'))])->name('*.php') as $file) {
        $relative = Str::after($file->getRealPath(), app_path().DIRECTORY_SEPARATOR);
        $class = 'App\\'.str_replace(['/', '.php'], ['\\', ''], $relative);
        if (class_exists($class) && isset(class_uses_recursive($class)[HasFilters::class])) {
            $pages[] = $class;
        }
    }

    return $pages;
}

function oldPeriodQuery(): string
{
    return http_build_query(['filters' => [
        'filterType' => 'period', 'presetPeriod' => 'last_30_days', 'startDate' => '2026-01-23', 'endDate' => '2026-12-22',
    ]]);
}

it('never shows a date before the month on any report page over the LAN', function () {
    $checked = 0;
    foreach (reportPagesWithFilters() as $page) {
        if (! $page::canAccess()) {
            continue;
        }
        try {
            $path = parse_url($page::getUrl(), PHP_URL_PATH);
        } catch (Throwable) {
            continue; // detail pages need a record; covered below
        }
        $response = $this->get("http://localturbo.system{$path}?".oldPeriodQuery());

        if ($response->status() !== 200) {
            continue;
        }
        $checked++;
        expect($response->getContent())->not->toContain('2026-01-23', "{$page} kept the old start date");
    }

    expect($checked)->toBeGreaterThan(10);
});

it('counts only this month\'s shifts when the URL asks for the whole year', function () {
    Shift::factory()->count(3)->create(['start_at' => '2026-03-01 09:00:00', 'end_at' => '2026-03-01 20:00:00']);
    Shift::factory()->create(['start_at' => '2026-12-05 09:00:00', 'end_at' => '2026-12-05 20:00:00']);

    $html = $this->get('http://localturbo.system/admin/period-shift-report?'.oldPeriodQuery())->getContent();

    expect($html)->toContain('1 شفت')->not->toContain('4 شفت');
});

it('keeps the whole period on the public address', function () {
    Shift::factory()->count(3)->create(['start_at' => '2026-03-01 09:00:00', 'end_at' => '2026-03-01 20:00:00']);
    Shift::factory()->create(['start_at' => '2026-12-05 09:00:00', 'end_at' => '2026-12-05 20:00:00']);

    $html = $this->get('https://shop.turbosoftspace.com/admin/period-shift-report?'.oldPeriodQuery())->getContent();

    expect($html)->toContain('4 شفت')->toContain('2026-01-23');
});

it('ignores forwarded or Cloudflare headers sent from a LAN device', function () {
    Shift::factory()->count(3)->create(['start_at' => '2026-03-01 09:00:00', 'end_at' => '2026-03-01 20:00:00']);
    Shift::factory()->create(['start_at' => '2026-12-05 09:00:00', 'end_at' => '2026-12-05 20:00:00']);

    $html = $this->withServerVariables(['REMOTE_ADDR' => '192.168.1.20'])
        ->withHeaders(['X-Forwarded-Host' => 'shop.turbosoftspace.com', 'CF-Connecting-IP' => '41.33.1.2'])
        ->get('http://localturbo.system/admin/period-shift-report?'.oldPeriodQuery())
        ->getContent();

    expect($html)->toContain('1 شفت')->not->toContain('4 شفت');
});

it('clamps the cashier and product detail pages\' URL dates', function () {
    $product = Product::factory()->create();
    $user = User::factory()->create();

    foreach ([
        "/admin/reports/cashier-performance/{$user->id}",
        "/admin/reports/product-sales/{$product->id}",
    ] as $path) {
        $response = $this->get("http://localturbo.system{$path}?startDate=2026-01-23&endDate=2026-12-22")->assertOk();

        expect($response->getContent())->not->toContain('2026-01-23');
    }
});

it('wires the clamp hook on a fresh boot, as each production request does', function () {
    // Livewire keeps its hook list in a static that survives between tests,
    // which once hid a hook registered too late to ever run in production.
    (new ReflectionProperty(ComponentHookRegistry::class, 'componentHooks'))->setValue(null, []);
    $this->refreshApplication();
    $this->artisan('migrate');
    $this->withoutVite();
    Carbon::setTestNow('2026-12-22 02:00:00');
    config(['app.url' => 'https://shop.turbosoftspace.com']);
    $this->actingAs(User::factory()->admin()->create());
    app(FeatureService::class)->enable(OptionalFeature::LOCAL_REPORTS_CURRENT_MONTH);

    $response = $this->get('http://localturbo.system/admin/period-shift-report?'.oldPeriodQuery())->assertOk();

    expect($response->getContent())->not->toContain('2026-01-23');
});

it('picks only the latest shift when "specific shifts" has none picked', function () {
    Shift::factory()->count(3)->create(['start_at' => '2026-03-01 09:00:00', 'end_at' => '2026-03-01 20:00:00']);
    Shift::factory()->create(['start_at' => '2026-12-05 09:00:00', 'end_at' => '2026-12-05 20:00:00']);
    $latest = Shift::factory()->create(['start_at' => '2026-12-20 09:00:00', 'end_at' => '2026-12-20 20:00:00']);

    expect(LocalReportWindow::defaultShiftIds())->toBe([(string) $latest->id]);

    $html = $this->get('http://localturbo.system/admin/period-shift-report?'.http_build_query(['filters' => ['filterType' => 'shifts']]))
        ->assertOk()->getContent();

    expect($html)->toContain('1 شفت')->not->toContain('4 شفت')->not->toContain('جميع الشفتات');
});

it('shows nothing, not everything, in a month without shifts', function () {
    Shift::factory()->count(3)->create(['start_at' => '2026-03-01 09:00:00', 'end_at' => '2026-03-01 20:00:00']);

    expect(LocalReportWindow::defaultShiftIds())->toBe(['0']);

    $html = $this->get('http://localturbo.system/admin/period-shift-report?'.http_build_query(['filters' => ['filterType' => 'shifts']]))
        ->assertOk()->getContent();

    expect($html)->not->toContain('3 شفت')->not->toContain('جميع الشفتات');
});

it('fills empty period dates with this month', function () {
    Shift::factory()->count(3)->create(['start_at' => '2026-03-01 09:00:00', 'end_at' => '2026-03-01 20:00:00']);
    Shift::factory()->create(['start_at' => '2026-12-05 09:00:00', 'end_at' => '2026-12-05 20:00:00']);

    $html = $this->get('http://localturbo.system/admin/period-shift-report?'.http_build_query(['filters' => ['filterType' => 'period', 'presetPeriod' => 'custom', 'startDate' => '', 'endDate' => '']]))
        ->assertOk()->getContent();

    expect($html)->toContain('1 شفت')->not->toContain('4 شفت')->not->toContain('جميع الشفتات');
});

it('keeps "specific shifts" with none picked as every shift on the public address', function () {
    Shift::factory()->count(3)->create(['start_at' => '2026-03-01 09:00:00', 'end_at' => '2026-03-01 20:00:00']);
    Shift::factory()->create(['start_at' => '2026-12-05 09:00:00', 'end_at' => '2026-12-05 20:00:00']);

    $html = $this->get('https://shop.turbosoftspace.com/admin/period-shift-report?'.http_build_query(['filters' => ['filterType' => 'shifts']]))
        ->assertOk()->getContent();

    expect($html)->toContain('4 شفت');
});

it('limits the detail pages\' empty shift choice to this month', function () {
    $old = Shift::factory()->create(['start_at' => '2026-03-01 09:00:00', 'end_at' => '2026-03-01 20:00:00']);
    Shift::factory()->create(['start_at' => '2026-12-02 09:00:00', 'end_at' => '2026-12-02 20:00:00']);
    $new = Shift::factory()->create(['start_at' => '2026-12-05 09:00:00', 'end_at' => '2026-12-05 20:00:00']);
    $user = User::factory()->create();

    Livewire\Livewire::withQueryParams(['filterType' => 'shifts'])
        ->test(CashierPerformanceDetails::class, ['record' => $user->id])
        ->assertSet('shifts', [(string) $new->id]);
});

it('trusts the Cloudflare header when the tunnel reaches the server by its own LAN address', function () {
    Shift::factory()->count(3)->create(['start_at' => '2026-03-01 09:00:00', 'end_at' => '2026-03-01 20:00:00']);
    Shift::factory()->create(['start_at' => '2026-12-05 09:00:00', 'end_at' => '2026-12-05 20:00:00']);

    $html = $this->withServerVariables(['REMOTE_ADDR' => '192.168.1.5', 'SERVER_ADDR' => '192.168.1.5'])
        ->withHeaders(['CF-Connecting-IP' => '41.33.1.2'])
        ->get('http://localturbo.system/admin/period-shift-report?'.oldPeriodQuery())
        ->assertOk()->getContent();

    expect($html)->toContain('4 شفت');
});

it('accepts extra public hosts from LOCAL_REPORTS_PUBLIC_HOSTS', function () {
    config(['app.url' => 'http://localturbo.system', 'app.external_url' => 'http://localturbo.system', 'app.local_reports_public_hosts' => 'royal-gate.turbospace.click, localturbo.system']);
    Shift::factory()->count(3)->create(['start_at' => '2026-03-01 09:00:00', 'end_at' => '2026-03-01 20:00:00']);
    Shift::factory()->create(['start_at' => '2026-12-05 09:00:00', 'end_at' => '2026-12-05 20:00:00']);

    expect(LocalReportWindow::publicHosts())->toBe(['royal-gate.turbospace.click']);

    $html = $this->get('https://royal-gate.turbospace.click/admin/period-shift-report?'.oldPeriodQuery())->assertOk()->getContent();

    expect($html)->toContain('4 شفت');
});

it('shows the vendor how the current request is classified', function () {
    $vendor = User::factory()->create(['is_vendor' => true]);
    $this->actingAs($vendor);

    $this->get('http://localturbo.system/admin/vendor-console')
        ->assertOk()
        ->assertSee('محلي (الشهر الحالي فقط)')
        ->assertSee('localturbo.system')
        ->assertSee('shop.turbosoftspace.com');
});
