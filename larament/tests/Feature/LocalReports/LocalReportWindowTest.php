<?php

use App\Enums\OptionalFeature;
use App\Filament\Pages\Reports\ChannelPerformanceReport;
use App\Filament\Pages\Reports\PeriodShiftReport;
use App\Filament\Resources\Orders\Pages\ListOrders;
use App\Models\Order;
use App\Models\Shift;
use App\Models\User;
use App\Services\FeatureService;
use App\Support\LocalReports\LocalReportWindow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

uses(RefreshDatabase::class);

beforeEach(function () {
    Carbon::setTestNow('2026-12-20 12:00:00');
    config(['app.url' => 'https://shop.turbosoftspace.com', 'app.external_url' => 'https://shop.turbosoftspace.com']);
    actingAs(User::factory()->admin()->create());
    LocalReportWindow::flush();
});

afterEach(function () {
    Carbon::setTestNow();
});

function enableLocalWindow(): void
{
    app(FeatureService::class)->enable(OptionalFeature::LOCAL_REPORTS_CURRENT_MONTH);
    LocalReportWindow::flush();
}

function bindRequest(string $url, array $headers = []): void
{
    $request = Request::create($url);
    foreach ($headers as $name => $value) {
        $request->headers->set($name, $value);
    }
    app()->instance('request', $request);
    LocalReportWindow::flush();
}

it('is off by default, so local requests see everything', function () {
    bindRequest('http://localturbo.system/admin');

    expect(LocalReportWindow::isRestricted())->toBeFalse()
        ->and(LocalReportWindow::clampFilters(['startDate' => '2026-10-01']))->toBe(['startDate' => '2026-10-01']);
});

it('restricts localturbo.system and LAN IPs when on', function (string $url) {
    enableLocalWindow();
    bindRequest($url);

    expect(LocalReportWindow::isRestricted())->toBeTrue();
})->with([
    'local domain' => 'http://localturbo.system/admin',
    'LAN ip' => 'http://192.168.1.10/admin',
]);

it('does not restrict requests through the public tunnel', function (string $url, array $headers) {
    enableLocalWindow();
    bindRequest($url, $headers);

    expect(LocalReportWindow::isRestricted())->toBeFalse();
})->with([
    'public host' => ['https://shop.turbosoftspace.com/admin', []],
    'cloudflare header' => ['http://localturbo.system/admin', ['CF-Connecting-IP' => '41.33.1.2']],
]);

it('never treats a local APP_URL as the public address', function () {
    config(['app.url' => 'http://localturbo.system', 'app.external_url' => 'http://192.168.1.5']);
    enableLocalWindow();
    bindRequest('http://localturbo.system/admin');

    expect(LocalReportWindow::publicHosts())->toBe([])
        ->and(LocalReportWindow::isRestricted())->toBeTrue();
});

it('clamps dates, shifts and comparisons to the current month', function () {
    enableLocalWindow();
    bindRequest('http://localturbo.system/admin');

    $old = Shift::factory()->create(['start_at' => '2026-11-28 09:00:00']);
    $new = Shift::factory()->create(['start_at' => '2026-12-02 09:00:00']);

    expect(LocalReportWindow::clampFilters([
        'startDate' => '2026-10-01',
        'endDate' => '2026-12-15',
        'shifts' => [(string) $old->id, (string) $new->id],
        'shift_id' => $old->id,
        'compareTo' => 'previous',
    ]))->toBe([
        'startDate' => '2026-12-01',
        'endDate' => '2026-12-15',
        'shifts' => [(string) $new->id],
        'shift_id' => null,
        'compareTo' => 'none',
    ]);
});

it('hides presets that lie before the month', function () {
    enableLocalWindow();
    bindRequest('http://localturbo.system/admin');

    $options = LocalReportWindow::presetOptions([
        'today' => 'اليوم', 'last_month' => 'الشهر الماضي', 'last_3_months' => 'آخر 3 شهور', 'this_year' => 'هذا العام', 'last_7_days' => 'آخر 7 أيام',
    ]);

    expect(array_keys($options))->toBe(['today', 'last_7_days'])
        ->and(LocalReportWindow::minDate())->toBe('2026-12-01');
});

it('quietly clamps a report page filter typed before the month', function () {
    enableLocalWindow();

    Livewire::withHeaders(['Host' => 'localturbo.system'])
        ->test(PeriodShiftReport::class)
        ->set('filters.presetPeriod', 'custom')
        ->set('filters.startDate', '2026-09-01')
        ->assertSet('filters.startDate', '2026-12-01')
        ->assertHasNoErrors();
});

it('keeps the full period for the public tunnel address', function () {
    enableLocalWindow();

    $filters = ['filters' => ['filterType' => 'period', 'presetPeriod' => 'custom', 'startDate' => '2026-09-01', 'endDate' => '2026-12-20']];

    // Livewire's test broker sends headers with the first render only.
    Livewire::withHeaders(['CF-Connecting-IP' => '41.33.1.2'])
        ->withQueryParams($filters)
        ->test(PeriodShiftReport::class)
        ->assertSet('filters.startDate', '2026-09-01');
});

it('clamps a period that arrives in the page URL over the LAN', function () {
    enableLocalWindow();

    Livewire::withQueryParams(['filters' => ['filterType' => 'period', 'presetPeriod' => 'custom', 'startDate' => '2026-09-01', 'endDate' => '2026-12-20']])
        ->test(PeriodShiftReport::class)
        ->assertSet('filters.startDate', '2026-12-01');
});

it('turns comparisons off in the channels report over the LAN', function () {
    enableLocalWindow();

    Livewire::test(ChannelPerformanceReport::class)
        ->set('filters.compareTo', 'previous')
        ->assertSet('filters.compareTo', 'none');
});

it('lists only this month\'s orders over the LAN', function () {
    enableLocalWindow();

    $old = Order::factory()->create(['created_at' => '2026-11-10 10:00:00']);
    $new = Order::factory()->create(['created_at' => '2026-12-05 10:00:00']);

    Livewire::test(ListOrders::class)
        ->assertCanSeeTableRecords([$new])
        ->assertCanNotSeeTableRecords([$old]);
});

it('selects only the latest shift when switching to specific shifts', function () {
    Shift::factory()->create(['start_at' => '2026-12-02 09:00:00']);
    $latest = Shift::factory()->create(['start_at' => '2026-12-19 09:00:00']);

    Livewire::withHeaders(['CF-Connecting-IP' => '41.33.1.2'])
        ->test(PeriodShiftReport::class)
        ->set('filters.shifts', ['1', '2'])
        ->set('filters.filterType', 'shifts')
        ->assertSet('filters.shifts', [(string) $latest->id]);
});
