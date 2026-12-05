<?php

use App\Enums\OptionalFeature;
use App\Models\OrderReturn;
use App\Models\OrderTypeRow;
use App\Services\ChannelPerformanceReportService;
use App\Services\FeatureService;
use App\Services\Orders\Instant\DirectReturnService;
use App\Services\ProductsSalesReportService;
use App\Services\Reports\Channels\ChannelReportFilters;
use App\Services\Reports\ProductDetailReportService;
use App\Services\Reports\ReturnsAggregates;
use App\Services\Reports\TaxReportService;
use App\Sync\Builders\DaySummaryBuilder;
use App\Sync\Builders\OrderReturnBuilder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Str;
use Tests\Support\SafetyNet;

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    app(FeatureService::class)->updateFeatures([
        OptionalFeature::RETURNS->value => true,
        OptionalFeature::DIRECT_ITEM_RETURNS->value => true,
    ]);

    ['user' => $this->user, 'shift' => $this->shift] = SafetyNet::till();
    OrderTypeRow::query()->where('code', 'instant_sale')->update(['is_active' => true]);
    $this->shirt = SafetyNet::product(price: 120, cost: 50, stock: 10);
});

it('includes direct barcode returns in ReturnsAggregates, ChannelPerformance, ProductReports, and Sync builders', function () {
    $result = app(DirectReturnService::class)->process(
        clientUuid: (string) Str::uuid(),
        lines: [['product_id' => $this->shirt->id, 'quantity' => 2, 'unit_price' => 110]],
        reason: 'بدون فاتورة',
        shiftId: $this->shift->id,
        userId: $this->user->id,
        refundMethod: 'cash',
    );

    /** @var OrderReturn $return */
    $return = $result['return'];

    $aggregates = app(ReturnsAggregates::class);
    $summary = $aggregates->forShifts([$this->shift->id]);

    // Refund = 220, restocked cost = 2 * 50 = 100, profit impact = 220 - 100 = 120.
    expect($summary['returnsCount'])->toBe(1)
        ->and((float) $summary['returnsAmount'])->toBe(220.0)
        ->and((float) $summary['cashRefunds'])->toBe(220.0)
        ->and((float) $summary['returnsProfitImpact'])->toBe(120.0)
        ->and((float) $summary['restockedQuantity'])->toBe(2.0)
        ->and((float) $summary['itemsRefunds'])->toBe(220.0);

    $byChannel = $aggregates->groupedBy(
        $aggregates->periodQuery(now()->toDateString(), now()->toDateString()),
        'ro.type',
    );

    expect($byChannel)->toHaveKey('instant_sale')
        ->and((float) $byChannel['instant_sale']['amount'])->toBe(220.0)
        ->and((float) $byChannel['instant_sale']['profit_impact'])->toBe(120.0)
        ->and((float) $byChannel['instant_sale']['quantity'])->toBe(2.0);

    $filters = ChannelReportFilters::fromArray([
        'startDate' => now()->toDateString(),
        'endDate' => now()->toDateString(),
        'compareTo' => ChannelReportFilters::COMPARE_NONE,
    ]);
    $channelRows = app(ChannelPerformanceReportService::class)->channelRows($filters);

    expect($channelRows)->toHaveKey('instant_sale')
        ->and((float) $channelRows['instant_sale']['refunds'])->toBe(220.0);

    $trend = app(ChannelPerformanceReportService::class)->trend($filters);
    expect($trend['series'])->toHaveKey('instant_sale')
        ->and((float) $trend['series']['instant_sale']['values'][now()->toDateString()]['net_sales'])->toBe(-220.0);

    $taxByType = app(TaxReportService::class)->byOrderType(now()->toDateString(), now()->toDateString(), [$this->shift->id]);
    expect($taxByType)->not->toHaveKey('type:');

    $productReturns = app(ProductsSalesReportService::class)
        ->productReturnsQuery(now()->toDateString(), now()->toDateString(), [$this->shift->id])
        ->get()
        ->keyBy('product_id');

    expect($productReturns)->toHaveKey($this->shirt->id)
        ->and((float) $productReturns[$this->shirt->id]->returned_quantity)->toBe(2.0)
        ->and((float) $productReturns[$this->shirt->id]->refund_amount)->toBe(220.0)
        ->and((float) $productReturns[$this->shirt->id]->profit_impact)->toBe(120.0);

    $detail = app(ProductDetailReportService::class)->summary(
        $this->shirt->id,
        now()->toDateString(),
        now()->toDateString(),
        [$this->shift->id],
    );
    expect((float) $detail['returned_quantity'])->toBe(2.0)
        ->and((float) $detail['refunds'])->toBe(220.0);

    $syncPayload = app(OrderReturnBuilder::class)->build((string) $return->uuid);
    expect($syncPayload)->not->toBeNull()
        ->and($syncPayload['is_direct'])->toBeTrue()
        ->and($syncPayload['order_uuid'])->toBeNull()
        ->and($syncPayload['order_type'])->toBe('instant_sale')
        ->and($syncPayload['items'][0]['product_uuid'])->toBe($this->shirt->uuid)
        ->and($syncPayload['items'][0]['default_unit_price'])->toBe('120.00')
        ->and($syncPayload['items'][0]['unit_price'])->toBe('110.00');

    $daySummary = app(DaySummaryBuilder::class)
        ->withKey($this->shift->business_date->toDateString())
        ->build('');
    expect($daySummary)->not->toBeNull();
});
