<?php

/**
 * Test-only POS control hooks (pos_e2e database only).
 * Usage: php /e2e-ctl/pos.php <action> [args...]
 * Prints exactly one JSON line on stdout.
 */
declare(strict_types=1);

require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Enums\OptionalFeature;
use App\Enums\OrderBehavior;
use App\Enums\OrderStatus;
use App\Enums\SettingKey;
use App\Models\Category;
use App\Models\DailySnapshot;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use App\Modules\WebOrders\Services\WebApiService;
use App\Orders\OrderTypeCatalog;
use App\Services\FeatureService;
use App\Services\InventoryDailyAggregationService;
use App\Services\Orders\OrderReturnService;
use App\Services\Orders\OrderService;
use App\Services\SettingsService;
use App\Services\ShiftService;
use App\Services\ShiftsReportService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

function ctlOut(array $payload, int $exitCode = 0): never
{
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES).PHP_EOL;
    exit($exitCode);
}

function ctlEnumValue(mixed $value): mixed
{
    return $value instanceof BackedEnum ? $value->value : $value;
}

function ctlAdmin(): User
{
    // DEFAULT_USER_EMAIL may be unset in a fresh checkout's .env (config value null).
    $email = (string) (config('app.default_user.email') ?: 'admin@example.com');
    $admin = User::where('email', $email)->firstOrFail();
    Auth::login($admin);

    return $admin;
}

/** @return list<string> */
function ctlWebTypes(): array
{
    return app(OrderTypeCatalog::class)->codesWithBehavior([
        OrderBehavior::WEB_DELIVERY,
        OrderBehavior::WEB_TAKEAWAY,
    ]);
}

function ctlFindWebOrder(string $keyOrNumber): ?Order
{
    $webTypes = ctlWebTypes();

    return Order::query()
        ->whereIn('type', $webTypes)
        ->where(function ($query) use ($keyOrNumber): void {
            $query->where('web_order_key', $keyOrNumber)
                ->orWhere('order_number', $keyOrNumber);
        })
        ->latest('id')
        ->first();
}

function ctlFormatOrder(Order $order): array
{
    $order->loadMissing(['customer', 'items.product']);

    return [
        'id' => (int) $order->id,
        'order_number' => $order->order_number,
        'type' => (string) $order->type,
        'status' => ctlEnumValue($order->status),
        'payment_status' => ctlEnumValue($order->payment_status),
        'web_order_key' => $order->web_order_key,
        'web_preferences' => $order->web_preferences,
        'customer' => $order->customer ? [
            'id' => (int) $order->customer->id,
            'name' => $order->customer->name,
            'phone' => $order->customer->phone,
            'region' => $order->customer->region,
            'address' => $order->customer->address,
        ] : null,
        'order_notes' => $order->order_notes,
        'kitchen_notes' => $order->kitchen_notes,
        'sub_total' => (float) $order->sub_total,
        'tax' => (float) $order->tax,
        'discount' => (float) $order->discount,
        'service' => (float) $order->service,
        'total' => (float) $order->total,
        'web_pos_diff' => $order->web_pos_diff !== null ? (float) $order->web_pos_diff : null,
        'shift_id' => (int) $order->shift_id,
        'lines' => $order->items->map(fn (OrderItem $item): array => [
            'id' => (int) $item->id,
            'product_id' => (int) $item->product_id,
            'product_ref' => $item->product?->product_ref,
            'product_name' => $item->product?->name,
            'quantity' => (float) $item->quantity,
            'price' => (float) $item->price,
            'total' => (float) $item->total,
            'notes' => $item->notes,
        ])->values()->all(),
    ];
}

/**
 * The POS website sync queue (ADR 0002), or null on a POS build without it.
 */
function ctlWebsiteSyncQueue(): ?object
{
    $class = 'App\\Modules\\WebOrders\\Services\\WebsiteSyncQueue';

    return class_exists($class) ? app($class) : null;
}

function ctlWebsiteSyncState(): array
{
    $sync = ctlWebsiteSyncQueue();
    if ($sync === null) {
        return ['available' => false];
    }

    return [
        'available' => true,
        'paused' => $sync->isPaused(),
        'paused_reason' => $sync->pausedReason(),
        'pending' => $sync->pendingCount(),
        'failed' => $sync->failedCount(),
        'last_error' => $sync->lastError(),
    ];
}

function ctlShiftDayState(): array
{
    $shifts = app(ShiftService::class);
    $inventory = app(InventoryDailyAggregationService::class);

    return [
        'shift_open' => $shifts->getCurrentShift() !== null,
        'day_open' => $inventory->dayStatus() !== null,
    ];
}

function ctlRequireArg(array $args, int $index, string $name): string
{
    $value = $args[$index] ?? '';
    if ($value === '') {
        throw new InvalidArgumentException("Missing required argument: {$name}");
    }

    return $value;
}

if (config('database.connections.mysql.database') !== 'pos_e2e' || DB::connection()->getDatabaseName() !== 'pos_e2e') {
    ctlOut(['error' => 'Refusing to run: POS database is not pos_e2e'], 2);
}

$action = $argv[1] ?? '';
$args = array_slice($argv, 2);

try {
    $result = match ($action) {
        'shift-close' => (function () use ($args): array {
            ctlAdmin();
            $shifts = app(ShiftService::class);
            $shift = $shifts->getCurrentShift();
            if ($shift !== null) {
                if (($args[0] ?? '') === '--settle') {
                    // Close leftover open test orders locally without firing website callbacks.
                    Order::where('shift_id', $shift->id)
                        ->whereNotIn('status', [OrderStatus::COMPLETED->value, OrderStatus::CANCELLED->value])
                        ->update(['status' => OrderStatus::CANCELLED->value]);
                }
                $stats = app(ShiftsReportService::class)->calculateShiftStats($shift);
                $shifts->endShift((float) ($stats['availableCash'] ?? 0));
            }

            return ctlShiftDayState();
        })(),

        'shift-open' => (function (): array {
            $admin = ctlAdmin();
            $shifts = app(ShiftService::class);
            if ($shifts->getCurrentShift() === null) {
                $shifts->startShift(0, $admin);
            }

            return ctlShiftDayState() + ['shift_id' => $shifts->getCurrentShift()?->id];
        })(),

        'day-close' => (function (): array {
            ctlAdmin();
            $inventory = app(InventoryDailyAggregationService::class);
            if ($inventory->dayStatus() !== null) {
                $inventory->closeDay();
            }

            return ctlShiftDayState();
        })(),

        'day-open' => (function (): array {
            ctlAdmin();
            $inventory = app(InventoryDailyAggregationService::class);
            if ($inventory->dayStatus() === null) {
                $inventory->openDay();
            }

            return ctlShiftDayState();
        })(),

        'product-deactivate' => (function () use ($args): array {
            $ref = ctlRequireArg($args, 0, 'product_ref');
            $product = Product::where('product_ref', $ref)->firstOrFail();
            $product->update(['is_active' => false]);

            return ['product_ref' => $product->product_ref, 'is_active' => (bool) $product->is_active];
        })(),

        'product-activate' => (function () use ($args): array {
            $ref = ctlRequireArg($args, 0, 'product_ref');
            $product = Product::where('product_ref', $ref)->firstOrFail();
            $product->update(['is_active' => true]);

            return ['product_ref' => $product->product_ref, 'is_active' => (bool) $product->is_active];
        })(),

        'product-price' => (function () use ($args): array {
            $ref = ctlRequireArg($args, 0, 'product_ref');
            $rawPrice = ctlRequireArg($args, 1, 'price');
            if (! is_numeric($rawPrice) || (float) $rawPrice < 0) {
                throw new InvalidArgumentException('price must be a non-negative number');
            }
            $product = Product::where('product_ref', $ref)->firstOrFail();
            $product->update(['price' => (float) $rawPrice]);
            $product->refresh();

            return ['product_ref' => $product->product_ref, 'price' => (float) $product->price];
        })(),

        'pos-discount' => (function () use ($args): array {
            $orderId = (int) ctlRequireArg($args, 0, 'pos_order_id');
            $rawDiscount = ctlRequireArg($args, 1, 'discount');
            $discountType = $args[2] ?? 'value';
            if ($orderId <= 0) {
                throw new InvalidArgumentException('pos_order_id must be a positive integer');
            }
            if (! is_numeric($rawDiscount) || (float) $rawDiscount < 0) {
                throw new InvalidArgumentException('discount must be a non-negative number');
            }
            if (! in_array($discountType, ['percent', 'value'], true)) {
                throw new InvalidArgumentException('discount_type must be percent or value');
            }

            ctlAdmin();
            $order = Order::findOrFail($orderId);
            if (! in_array((string) $order->type, ctlWebTypes(), true)) {
                throw new RuntimeException("Order {$orderId} is not a web order");
            }

            $updated = app(WebApiService::class)->applyDiscount($order->id, (float) $rawDiscount, $discountType);

            return ctlFormatOrder($updated);
        })(),

        'last-web-order' => (function (): array {
            $order = Order::query()
                ->whereIn('type', ctlWebTypes())
                ->latest('id')
                ->first();
            if (! $order) {
                throw new RuntimeException('No web order found');
            }

            return ctlFormatOrder($order);
        })(),

        'web-order' => (function () use ($args): array {
            $key = ctlRequireArg($args, 0, 'order_number_or_key');
            $order = ctlFindWebOrder($key);
            if (! $order) {
                throw new RuntimeException("Web order not found: {$key}");
            }

            return ctlFormatOrder($order);
        })(),

        'web-order-count' => (function () use ($args): array {
            $key = ctlRequireArg($args, 0, 'order_number_or_key');
            $count = Order::query()
                ->whereIn('type', ctlWebTypes())
                ->where(function ($query) use ($key): void {
                    $query->where('web_order_key', $key)
                        ->orWhere('order_number', $key);
                })
                ->count();

            return ['key' => $key, 'count' => $count];
        })(),

        'status' => (function () use ($args): array {
            $orderId = (int) ctlRequireArg($args, 0, 'pos_order_id');
            $status = ctlRequireArg($args, 1, 'status');
            if ($orderId <= 0) {
                throw new InvalidArgumentException('pos_order_id must be a positive integer');
            }

            ctlAdmin();
            $order = Order::findOrFail($orderId);
            if (! in_array((string) $order->type, ctlWebTypes(), true)) {
                throw new RuntimeException("Order {$orderId} is not a web order");
            }

            $webApi = app(WebApiService::class);
            $orderService = app(OrderService::class);

            match ($status) {
                'processing' => DB::transaction(fn () => $webApi->acceptOrder($order->id)),
                'out_for_delivery' => $webApi->outForDelivery($order->id),
                'completed' => DB::transaction(function () use ($order, $orderService, $webApi): void {
                    $method = (($order->web_preferences['payment_method'] ?? 'cash') === 'card') ? 'card' : 'cash';
                    $orderService->completeOrder($order->id, [$method => (float) $order->total], false);
                    $webApi->completeOrder($order->id);
                }),
                'cancelled' => DB::transaction(function () use ($order, $orderService, $webApi): void {
                    $orderService->cancelOrder($order->id, 'تم إلغاء الطلب من واجهة الويب');
                    $webApi->rejectOrder($order->id);
                }),
                default => throw new InvalidArgumentException("Unsupported status: {$status}"),
            };

            // The cashier UI sends queued website updates after the response
            // (ADR 0002); this CLI hook has no response, so send them now.
            $sync = ctlWebsiteSyncQueue();
            if ($sync !== null) {
                $sync->sendDue();
            }

            $order->refresh();

            return [
                'id' => (int) $order->id,
                'order_number' => $order->order_number,
                'status' => ctlEnumValue($order->status),
                'website_sync' => ctlWebsiteSyncState(),
            ];
        })(),

        'website-sync' => ctlWebsiteSyncState(),

        'website-sync-run' => (function () use ($args): array {
            $sync = ctlWebsiteSyncQueue();
            if ($sync === null) {
                throw new RuntimeException('This POS build has no website sync queue');
            }
            // --probe: re-test a paused queue now instead of waiting 15 minutes.
            $sent = $sync->sendDue(in_array('--probe', $args, true));

            return ['sent' => $sent] + ctlWebsiteSyncState();
        })(),

        'website-sync-resume' => (function (): array {
            $sync = ctlWebsiteSyncQueue();
            if ($sync === null) {
                throw new RuntimeException('This POS build has no website sync queue');
            }
            // Same as saving the website settings in the admin panel.
            $sync->resume();
            $sent = $sync->sendDue();

            return ['sent' => $sent] + ctlWebsiteSyncState();
        })(),

        'can-accept-order' => (function (): array {
            $shifts = app(ShiftService::class);
            $inventory = app(InventoryDailyAggregationService::class);

            return [
                'can_accept' => app(WebApiService::class)->canAcceptOrder(),
                'shift_id' => app(WebApiService::class)->getShiftId(),
                'shift_open' => $shifts->getCurrentShift() !== null,
                'day_open' => $inventory->dayStatus() !== null,
                'today_snapshot' => DailySnapshot::where('date', today()->format('Y-m-d'))->exists(),
            ];
        })(),

        'daily-snapshot' => (function () use ($args): array {
            $mode = ctlRequireArg($args, 0, 'on|off');
            $today = today()->format('Y-m-d');
            if ($mode === 'on') {
                DailySnapshot::firstOrCreate(['date' => $today]);
            } elseif ($mode === 'off') {
                DailySnapshot::where('date', $today)->delete();
            } else {
                throw new InvalidArgumentException('Mode must be on or off');
            }

            return [
                'date' => $today,
                'today_snapshot' => DailySnapshot::where('date', $today)->exists(),
            ];
        })(),

        'pos-integration-token' => (function () use ($args): array {
            $settings = app(SettingsService::class);
            if (array_key_exists(0, $args) && $args[0] !== '') {
                $val = $args[0] === 'restore' ? (string) getenv('E2E_INTEGRATION_TOKEN') : $args[0];
                $settings->set(SettingKey::WEBSITE_INTEGRATION_TOKEN->value, $val);
            }

            return ['token' => (string) $settings->get(SettingKey::WEBSITE_INTEGRATION_TOKEN->value)];
        })(),

        'pos-product-create' => (function () use ($args): array {
            $ref = ctlRequireArg($args, 0, 'product_ref');
            $name = ctlRequireArg($args, 1, 'name');
            $rawPrice = ctlRequireArg($args, 2, 'price');
            $type = $args[3] ?? 'manufactured';
            if (! is_numeric($rawPrice) || (float) $rawPrice < 0) {
                throw new InvalidArgumentException('price must be a non-negative number');
            }
            if (! in_array($type, ['manufactured', 'consumable', 'raw_material'], true)) {
                throw new InvalidArgumentException('type must be manufactured, consumable, or raw_material');
            }

            $category = Category::firstOrCreate(['name' => 'منتجات الاختبار']);
            $product = Product::updateOrCreate(['product_ref' => $ref], [
                'name' => $name,
                'category_id' => $category->id,
                'price' => (float) $rawPrice,
                'cost' => 0,
                'type' => $type,
                'unit' => 'packet',
                'is_active' => true,
            ]);

            return [
                'id' => (int) $product->id,
                'product_ref' => $product->product_ref,
                'name' => $product->name,
                'price' => (float) $product->price,
                'type' => ctlEnumValue($product->type),
            ];
        })(),

        'pos-product-delete' => (function () use ($args): array {
            $ref = ctlRequireArg($args, 0, 'product_ref');
            $deleted = Product::where('product_ref', $ref)->delete();

            return ['product_ref' => $ref, 'deleted' => $deleted];
        })(),

        'pos-edit-items' => (function () use ($args): array {
            $orderId = (int) ctlRequireArg($args, 0, 'pos_order_id');
            $ref = ctlRequireArg($args, 1, 'product_ref');
            $qty = (float) ctlRequireArg($args, 2, 'quantity');
            if ($orderId <= 0 || $qty <= 0) {
                throw new InvalidArgumentException('pos_order_id and quantity must be positive');
            }

            ctlAdmin();
            $order = Order::with('items')->findOrFail($orderId);
            $addedProduct = Product::where('product_ref', $ref)->firstOrFail();

            $itemsData = $order->items->map(fn (OrderItem $item): array => [
                'product_id' => (int) $item->product_id,
                'quantity' => (float) $item->quantity,
                'price' => (float) $item->price,
                'notes' => $item->notes ?? '',
            ])->values()->all();

            $itemsData[] = [
                'product_id' => (int) $addedProduct->id,
                'quantity' => $qty,
                'price' => (float) $addedProduct->price,
                'notes' => '',
            ];

            $updated = app(OrderService::class)->updateOrderItems($order->id, $itemsData);

            return ctlFormatOrder($updated);
        })(),

        'pos-return' => (function () use ($args): array {
            $orderId = (int) ctlRequireArg($args, 0, 'pos_order_id');
            if ($orderId <= 0) {
                throw new InvalidArgumentException('pos_order_id must be a positive integer');
            }

            ctlAdmin();
            $order = Order::with('items')->findOrFail($orderId);
            $firstItem = $order->items->firstOrFail();
            $shift = app(ShiftService::class)->getCurrentShift();
            if (! $shift) {
                throw new RuntimeException('No open shift on POS');
            }

            $settings = app(SettingsService::class);
            $features = app(FeatureService::class);
            $wasEnabled = $features->isEnabled(OptionalFeature::RETURNS);
            if (! $wasEnabled) {
                $settings->set(SettingKey::FEATURE_RETURNS_ENABLED->value, 'true');
            }

            try {
                $returns = app(OrderReturnService::class);
                $refund = $returns->itemRefund($order, (int) $firstItem->id, (float) $firstItem->quantity);
                $orderReturn = $returns->processReturn(
                    order: $order,
                    returnItems: [['order_item_id' => (int) $firstItem->id, 'quantity' => (float) $firstItem->quantity, 'refund_amount' => $refund]],
                    reason: 'E2E return test',
                    refundDistribution: [['method' => 'cash', 'amount' => $refund]],
                    shiftId: (int) $shift->id,
                );
            } finally {
                if (! $wasEnabled) {
                    $settings->set(SettingKey::FEATURE_RETURNS_ENABLED->value, 'false');
                }
            }

            $order->refresh();

            return [
                'return_id' => (int) $orderReturn->id,
                'order_id' => (int) $order->id,
                'order_number' => $order->order_number,
                'status' => ctlEnumValue($order->status),
                'return_status' => ctlEnumValue($order->return_status),
                'total_refund' => (float) $orderReturn->total_refund,
            ];
        })(),

        default => throw new InvalidArgumentException("Unknown POS ctl action: {$action}"),
    };

    // Changes that the POS sends to the website (returns, edits, catalog: ADR 0002/0003) are
    // queued and sent after the response in the app; this CLI hook has none, so send now.
    if (in_array($action, ['pos-return', 'pos-discount', 'pos-edit-items', 'product-price', 'product-deactivate', 'product-activate'], true)) {
        ctlWebsiteSyncQueue()?->sendDue();
    }

    ctlOut($result);
} catch (Throwable $e) {
    ctlOut(['error' => $e->getMessage()], 1);
}
