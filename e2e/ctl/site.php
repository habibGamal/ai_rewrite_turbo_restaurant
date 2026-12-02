<?php

/**
 * Test-only website control hooks (central DB site_e2e + tenant e2e only).
 * Usage: php /e2e-ctl/site.php <action> [args...]
 * Prints exactly one JSON line on stdout.
 */
declare(strict_types=1);

require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Enums\SettingKey;
use App\Models\Tenant;
use App\Models\User;
use App\Plugins\CatalogProducts\src\Models\Category;
use App\Plugins\CatalogProducts\src\Models\Product;
use App\Plugins\LocationsDelivery\src\Models\Branch;
use App\Plugins\MetaMarketing\src\Capi\OrderPurchaseContents;
use App\Plugins\OrderManagement\src\Enums\OrderPosStatus;
use App\Plugins\OrderManagement\src\Enums\OrderStatus;
use App\Plugins\OrderManagement\src\Enums\PaymentStatus;
use App\Plugins\OrderManagement\src\Models\Order;
use App\Plugins\OrderManagement\src\Models\OrderStatusEvent;
use App\Plugins\OrderManagement\src\Services\IntegrationTokenService;
use App\Plugins\OrderManagement\src\Settings\OrderSettingKey;
use App\Plugins\PaymentProcessing\src\Models\PaymentEvent;
use App\Plugins\PaymentProcessing\src\Services\PaymentStateMachine;
use App\Plugins\PaymentProcessing\src\Services\PaymobService;
use App\Plugins\PaymentProcessing\src\Settings\PaymentSettingKey;
use App\Plugins\PosIntegration\src\Jobs\SendOrderToPosJob;
use App\Plugins\PosIntegration\src\Models\OrderPosDelivery;
use App\Plugins\PosIntegration\src\Models\OrderPosDeliveryAttempt;
use App\Plugins\PosIntegration\src\Models\ProductPosMapping;
use App\Plugins\PosIntegration\src\Services\OrderDeliveryDispatcher;
use App\Plugins\PosIntegration\src\Services\OrderDeliveryEligibility;
use App\Plugins\PosIntegration\src\Services\OrderPOSService;
use App\Plugins\PosIntegration\src\Services\PosCatalogDiff;
use App\Plugins\PosIntegration\src\Services\PosProductImporter;
use App\Plugins\PosIntegration\src\Services\POS\Contracts\OrderPOSPayloadBuilderInterface;
use App\Plugins\StoreSettings\src\Services\SettingService;
use Illuminate\Console\Scheduling\Schedule as ConsoleSchedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

function ctlOut(array $payload, int $exitCode = 0): never
{
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES).PHP_EOL;
    exit($exitCode);
}

function ctlEnumValue(mixed $value): mixed
{
    return $value instanceof BackedEnum ? $value->value : $value;
}

function ctlRequireArg(array $args, int $index, string $name): string
{
    $value = $args[$index] ?? '';
    if ($value === '') {
        throw new InvalidArgumentException("Missing required argument: {$name}");
    }

    return $value;
}

function ctlFormatDelivery(?OrderPosDelivery $delivery): ?array
{
    if (! $delivery) {
        return null;
    }

    $delivery->loadMissing(['attempts' => fn ($query) => $query->orderBy('attempt_number')]);

    return [
        'id' => (int) $delivery->id,
        'status' => ctlEnumValue($delivery->status),
        'attempts_count' => (int) $delivery->attempts_count,
        'failures_count' => (int) $delivery->failures_count,
        'run_attempts_count' => (int) $delivery->run_attempts_count,
        'long_retry_round' => (int) $delivery->long_retry_round,
        'next_retry_at' => $delivery->next_retry_at?->toIso8601String(),
        'unreachable_since' => $delivery->unreachable_since?->toIso8601String(),
        'sent_at' => $delivery->sent_at?->toIso8601String(),
        'generation' => $delivery->generation,
        'last_error' => $delivery->last_error,
        'attempts' => $delivery->attempts->map(fn (OrderPosDeliveryAttempt $attempt): array => [
            'attempt_number' => (int) $attempt->attempt_number,
            'queue_attempt' => $attempt->queue_attempt !== null ? (int) $attempt->queue_attempt : null,
            'trigger' => $attempt->trigger,
            'outcome' => $attempt->outcome,
            'error' => $attempt->error,
            'started_at' => $attempt->started_at?->toIso8601String(),
            'submitted_at' => $attempt->submitted_at?->toIso8601String(),
            'finished_at' => $attempt->finished_at?->toIso8601String(),
            'duration_ms' => $attempt->duration_ms !== null ? (int) $attempt->duration_ms : null,
        ])->values()->all(),
    ];
}

function ctlFormatOrder(Order $order): array
{
    $order->loadMissing('branch');
    $delivery = OrderPosDelivery::query()
        ->where('order_id', $order->id)
        ->first();

    return [
        'id' => (int) $order->id,
        'order_number' => $order->order_number,
        'type' => ctlEnumValue($order->type),
        'status' => ctlEnumValue($order->status),
        'payment_status' => ctlEnumValue($order->payment_status),
        'payment_method' => ctlEnumValue($order->payment_method),
        'pos_status' => ctlEnumValue($order->pos_status),
        'pos_failure_reason' => $order->pos_failure_reason,
        'branch_id' => (int) $order->branch_id,
        'branch_name' => $order->branch?->name,
        'branch_link' => $order->branch?->link,
        'address_id' => $order->address_id !== null ? (int) $order->address_id : null,
        'guest_user_id' => $order->guest_user_id !== null ? (int) $order->guest_user_id : null,
        'customer_name' => $order->customer_name,
        'customer_phone' => $order->customer_phone,
        'delivery_address' => $order->delivery_address,
        'note' => $order->note,
        'coupon_code' => $order->coupon_code,
        'sub_total' => (float) $order->sub_total,
        'tax' => (float) $order->tax,
        'service' => (float) $order->service,
        'discount' => (float) $order->discount,
        'delivery_fee' => (float) $order->delivery_fee,
        'total' => (float) $order->total,
        'merchant_order_id' => $order->merchant_order_id,
        'transaction_id' => $order->transaction_id,
        'paymob_order_id' => $order->paymob_order_id,
        'idempotency_key' => app(OrderPOSPayloadBuilderInterface::class)->idempotencyKey($order),
        'status_events' => OrderStatusEvent::query()
            ->where('order_id', $order->id)
            ->orderBy('id')
            ->get()
            ->map(fn (OrderStatusEvent $e): array => [
                'from_status' => ctlEnumValue($e->from_status),
                'to_status' => ctlEnumValue($e->to_status),
                'source' => $e->source,
            ])->values()->all(),
        'order_pos_delivery' => ctlFormatDelivery($delivery),
        // Returns and cash-order edits the POS sent after accept (website with order_pos_changes).
        'pos_changes' => Schema::connection('tenant')->hasTable('order_pos_changes')
            ? DB::connection('tenant')->table('order_pos_changes')
                ->where('order_id', $order->id)
                ->orderBy('id')
                ->get(['kind', 'amount', 'payload'])
                ->map(fn (object $c): array => [
                    'kind' => (string) $c->kind,
                    'amount' => (float) $c->amount,
                    'payload' => json_decode((string) $c->payload, true),
                ])->values()->all()
            : [],
    ];
}

/**
 * Inspect a central `jobs` row and return ['order_id' => int] if it is a
 * SendOrderToPosJob belonging to the `e2e` tenant, or null otherwise.
 */
function ctlMatchPosJob(object $row): ?array
{
    $payload = json_decode((string) $row->payload, true);
    if (! is_array($payload)) {
        return null;
    }

    if (($payload['tenant_id'] ?? null) !== 'e2e') {
        return null;
    }

    if (($payload['data']['commandName'] ?? null) !== SendOrderToPosJob::class) {
        return null;
    }

    $rawCommand = $payload['data']['command'] ?? null;
    if (! is_string($rawCommand) || $rawCommand === '') {
        return null;
    }

    try {
        $command = unserialize($rawCommand);
        if (! $command instanceof SendOrderToPosJob) {
            return null;
        }

        return ['order_id' => (int) $command->order->id];
    } catch (Throwable) {
        return null;
    }
}

function ctlPaymobWebhookHmac(array $transaction, string $hmacSecret): string
{
    $keys = [
        'amount_cents',
        'created_at',
        'currency',
        'error_occured',
        'has_parent_transaction',
        'id',
        'integration_id',
        'is_3d_secure',
        'is_auth',
        'is_capture',
        'is_refunded',
        'is_standalone_payment',
        'is_voided',
        'order.id',
        'owner',
        'pending',
        'source_data.pan',
        'source_data.sub_type',
        'source_data.type',
        'success',
    ];

    $concatenated = '';
    foreach ($keys as $key) {
        $value = $transaction;
        foreach (explode('.', $key) as $segment) {
            if (is_array($value) && array_key_exists($segment, $value)) {
                $value = $value[$segment];
            } else {
                $value = '';
                break;
            }
        }

        if (is_bool($value)) {
            $concatenated .= $value ? 'true' : 'false';
        } elseif ($value === null) {
            $concatenated .= '';
        } else {
            $concatenated .= (string) $value;
        }
    }

    return hash_hmac('sha512', $concatenated, $hmacSecret);
}

/**
 * Callback redirect HMAC uses flat keys (`order`, `source_data_pan`, ...) as implemented in
 * PaymobService::buildHmacStringForCallback() (lines 323-356).
 */
function ctlPaymobCallbackQuery(Order $order, SettingService $settings, string $hmacSecret, bool $success = true): array
{
    $integrationIds = array_values(array_filter(array_map(
        'trim',
        explode(',', (string) ($settings->get(PaymentSettingKey::PAYMOB_INTEGRATION_IDS->value) ?? ''))
    )));

    $fields = [
        'amount_cents' => (string) (int) round(((float) $order->total) * 100),
        'created_at' => ($order->created_at ?? now())->toIso8601String(),
        'currency' => (string) ($settings->get(PaymentSettingKey::PAYMOB_CURRENCY->value) ?: 'EGP'),
        'error_occured' => 'false',
        'has_parent_transaction' => 'false',
        'id' => (string) ($order->transaction_id ?: random_int(100000000, 999999999)),
        'integration_id' => (string) ($integrationIds[0] ?? '0'),
        'is_3d_secure' => 'true',
        'is_auth' => 'false',
        'is_capture' => 'false',
        'is_refunded' => 'false',
        'is_standalone_payment' => 'true',
        'is_voided' => 'false',
        'order' => (string) ($order->paymob_order_id ?: 0),
        'owner' => '0',
        'pending' => 'false',
        'source_data_pan' => '2346',
        'source_data_sub_type' => 'MasterCard',
        'source_data_type' => 'card',
        'success' => $success ? 'true' : 'false',
    ];

    $keys = [
        'amount_cents',
        'created_at',
        'currency',
        'error_occured',
        'has_parent_transaction',
        'id',
        'integration_id',
        'is_3d_secure',
        'is_auth',
        'is_capture',
        'is_refunded',
        'is_standalone_payment',
        'is_voided',
        'order',
        'owner',
        'pending',
        'source_data_pan',
        'source_data_sub_type',
        'source_data_type',
        'success',
    ];

    $concatenated = '';
    foreach ($keys as $key) {
        $concatenated .= (string) ($fields[$key] ?? '');
    }

    $hmac = hash_hmac('sha512', $concatenated, $hmacSecret);
    $fields['hmac'] = $hmac;

    return $fields;
}

function ctlBuildPaymobTransaction(Order $order, SettingService $settings): array
{
    $raw = $order->payment_data;
    if (is_string($raw)) {
        $decoded = json_decode($raw, true);
        $raw = is_array($decoded) ? $decoded : null;
    }

    // payment_data holds a stored Paymob transaction after a webhook, but only intention
    // metadata (client_secret, ...) before one (turbo_tenant PR #20): reuse it only when it
    // is a transaction.
    if (is_array($raw) && isset($raw['order']['merchant_order_id'])) {
        return $raw;
    }

    $integrationIds = array_values(array_filter(array_map(
        'trim',
        explode(',', (string) ($settings->get(PaymentSettingKey::PAYMOB_INTEGRATION_IDS->value) ?? ''))
    )));

    return [
        'id' => $order->transaction_id ?: (string) random_int(100000000, 999999999),
        'pending' => false,
        'amount_cents' => (int) round(((float) $order->total) * 100),
        'success' => true,
        'is_auth' => false,
        'is_capture' => false,
        'is_standalone_payment' => true,
        'is_voided' => false,
        'is_refunded' => false,
        'is_3d_secure' => true,
        'error_occured' => false,
        'has_parent_transaction' => false,
        'integration_id' => (int) ($integrationIds[0] ?? 0),
        'owner' => 0,
        'created_at' => ($order->created_at ?? now())->toIso8601String(),
        'currency' => (string) ($settings->get(PaymentSettingKey::PAYMOB_CURRENCY->value) ?: 'EGP'),
        'order' => [
            'id' => (int) ($order->paymob_order_id ?: 0),
            'merchant_order_id' => (string) ($order->merchant_order_id ?: ('ORD_'.$order->order_number.'_'.time())),
        ],
        'source_data' => [
            'pan' => '2346',
            'sub_type' => 'MasterCard',
            'type' => 'card',
        ],
    ];
}

/**
 * Wait until all queued/short-backoff SendOrderToPosJob rows for the given order IDs
 * finish processing or enter long retry delay.
 *
 * @param  list<int>  $orderIds
 */
function ctlWaitForOrders(array $orderIds, float $timeoutSeconds = 60.0): void
{
    if ($orderIds === []) {
        return;
    }

    $orderIdSet = array_flip($orderIds);
    $deadline = microtime(true) + $timeoutSeconds;

    while (true) {
        $stillPendingJob = false;
        $nowTs = time();
        $currentRows = DB::connection('mysql')->table('jobs')->orderBy('id')->get();
        foreach ($currentRows as $row) {
            $meta = ctlMatchPosJob($row);
            if ($meta === null || ! isset($orderIdSet[$meta['order_id']])) {
                continue;
            }
            if ($row->reserved_at !== null || (int) $row->available_at <= ($nowTs + 30)) {
                $stillPendingJob = true;
                break;
            }
        }

        $stillActiveDelivery = OrderPosDelivery::query()
            ->whereIn('order_id', $orderIds)
            ->whereIn('status', [OrderPosStatus::SENDING->value, OrderPosStatus::QUEUED->value])
            ->exists();

        if (! $stillPendingJob && ! $stillActiveDelivery) {
            return;
        }

        if (microtime(true) >= $deadline) {
            throw new RuntimeException('Timed out waiting for queue worker to process POS delivery jobs');
        }

        usleep(250000);
    }
}

if (config('database.connections.mysql.database') !== 'site_e2e' || DB::connection('mysql')->getDatabaseName() !== 'site_e2e') {
    ctlOut(['error' => 'Refusing to run: central database is not site_e2e'], 2);
}

$tenant = Tenant::find('e2e');
if (! $tenant) {
    ctlOut(['error' => 'Refusing to run: tenant e2e does not exist'], 2);
}

$tenant->run(function () use ($argv): void {
    if ((string) tenant('id') !== 'e2e') {
        ctlOut(['error' => 'Refusing to run: initialized tenant is not e2e'], 2);
    }

    $action = $argv[1] ?? '';
    $args = array_slice($argv, 2);

    try {
        $result = match ($action) {
            // A website product's price and on/off (catalog push checks, ADR 0003).
            'product' => (function () use ($args): array {
                $product = Product::query()->findOrFail((int) ctlRequireArg($args, 0, 'product_id'));

                return [
                    'id' => (int) $product->id,
                    'base_price' => (float) $product->base_price,
                    'price_after_discount' => (float) $product->price_after_discount,
                    'is_active' => (bool) $product->is_active,
                ];
            })(),

            'order' => (function () use ($args): array {
                $orderNumber = ctlRequireArg($args, 0, 'order_number');
                $order = Order::where('order_number', $orderNumber)->firstOrFail();

                return ctlFormatOrder($order);
            })(),

            'last-order' => (function (): array {
                $order = Order::latest('id')->first();
                if (! $order) {
                    throw new RuntimeException('No order found');
                }

                return ctlFormatOrder($order);
            })(),

            'guest-order' => (function () use ($args): array {
                $orderNumber = ctlRequireArg($args, 0, 'order_number');
                $phone = $args[1] ?? null;
                $order = Order::with('guestUser.area')
                    ->where('order_number', $orderNumber)
                    ->firstOrFail();
                if (! $order->isGuestOrder()) {
                    throw new RuntimeException("Order {$orderNumber} is not a guest order");
                }
                if ($phone !== null && $phone !== '' && $order->customer_phone !== $phone && $order->guestUser?->phone !== $phone) {
                    throw new RuntimeException("Guest phone mismatch for order {$orderNumber}");
                }

                return ctlFormatOrder($order) + [
                    'is_guest' => true,
                    'guest_user' => $order->guestUser ? [
                        'id' => (int) $order->guestUser->id,
                        'name' => $order->guestUser->name,
                        'phone' => $order->guestUser->phone,
                        'phone_country_code' => $order->guestUser->phone_country_code,
                        'area_id' => $order->guestUser->area_id !== null ? (int) $order->guestUser->area_id : null,
                    ] : null,
                ];
            })(),

            'site-setting' => (function () use ($args): array {
                $key = ctlRequireArg($args, 0, 'setting_key');
                $settings = app(SettingService::class);
                $allowed = [
                    SettingKey::WORK_TIMES->value => SettingKey::WORK_TIMES,
                    SettingKey::ACCEPT_ORDERS_AFTER_WORK_TIMES->value => SettingKey::ACCEPT_ORDERS_AFTER_WORK_TIMES,
                    PaymentSettingKey::COD_FEE->value => PaymentSettingKey::COD_FEE,
                    PaymentSettingKey::ONLINE_PAYMENTS_ENABLED->value => PaymentSettingKey::ONLINE_PAYMENTS_ENABLED,
                    OrderSettingKey::SIMPLIFIED_ADDRESS_ENABLED->value => OrderSettingKey::SIMPLIFIED_ADDRESS_ENABLED,
                ];
                if (! isset($allowed[$key])) {
                    throw new InvalidArgumentException("Unsupported setting key: {$key}");
                }
                $def = $allowed[$key];
                if (array_key_exists(1, $args)) {
                    $raw = $args[1];
                    $parsed = match ($key) {
                        SettingKey::WORK_TIMES->value => (function () use ($raw): array {
                            if ($raw === 'clear' || $raw === 'empty') {
                                return [];
                            }
                            if ($raw === 'all-closed') {
                                return array_map(fn (string $day): array => [
                                    'day' => $day,
                                    'from' => '00:00',
                                    'to' => '00:01',
                                    'closed' => true,
                                ], ['Saturday', 'Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday']);
                            }
                            $decoded = json_decode($raw, true);
                            if (json_last_error() !== JSON_ERROR_NONE || ! is_array($decoded)) {
                                throw new InvalidArgumentException('work_times value must be a JSON array, "all-closed", or "clear"');
                            }

                            return $decoded;
                        })(),
                        SettingKey::ACCEPT_ORDERS_AFTER_WORK_TIMES->value,
                        PaymentSettingKey::ONLINE_PAYMENTS_ENABLED->value,
                        OrderSettingKey::SIMPLIFIED_ADDRESS_ENABLED->value => (function () use ($raw, $key): bool {
                            $bool = filter_var($raw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                            if ($bool === null) {
                                throw new InvalidArgumentException("{$key} must be a boolean");
                            }

                            return $bool;
                        })(),
                        PaymentSettingKey::COD_FEE->value => (function () use ($raw): float {
                            if (! is_numeric($raw) || (float) $raw < 0) {
                                throw new InvalidArgumentException('cod_fee must be a non-negative number');
                            }

                            return (float) $raw;
                        })(),
                    };
                    $settings->set($def, $parsed);
                }

                return ['key' => $key, 'value' => $settings->get($def)];
            })(),

            'catalog-diff' => (function (): array {
                $changes = app(PosCatalogDiff::class)->findProductsWithPriceChanges();

                return [
                    'count' => $changes->count(),
                    'items' => $changes->values()->all(),
                ];
            })(),

            'retry-due' => (function () use ($args): array {
                $orderNumber = $args[0] ?? null;
                $targetOrder = $orderNumber !== null && $orderNumber !== ''
                    ? Order::where('order_number', $orderNumber)->firstOrFail()
                    : null;

                $rows = DB::connection('mysql')->table('jobs')->orderBy('id')->get();
                $dueIds = [];
                $affectedOrderIds = [];

                foreach ($rows as $row) {
                    $meta = ctlMatchPosJob($row);
                    if ($meta === null) {
                        continue;
                    }
                    if ($targetOrder !== null && $meta['order_id'] !== (int) $targetOrder->id) {
                        continue;
                    }
                    $affectedOrderIds[$meta['order_id']] = true;
                    if ($row->reserved_at === null) {
                        $dueIds[] = (int) $row->id;
                    }
                }

                if ($targetOrder !== null) {
                    $affectedOrderIds[(int) $targetOrder->id] = true;
                }
                $affectedOrderIdList = array_keys($affectedOrderIds);

                if ($dueIds !== []) {
                    DB::connection('mysql')
                        ->table('jobs')
                        ->whereIn('id', $dueIds)
                        ->update(['available_at' => time()]);
                }

                ctlWaitForOrders($affectedOrderIdList);

                if ($targetOrder !== null) {
                    $targetOrder->refresh();
                    $delivery = OrderPosDelivery::where('order_id', $targetOrder->id)->first();

                    return [
                        'updated' => count($dueIds),
                        'order_number' => $targetOrder->order_number,
                        'pos_status' => ctlEnumValue($targetOrder->pos_status),
                        'delivery' => ctlFormatDelivery($delivery),
                    ];
                }

                $deliveries = OrderPosDelivery::query()
                    ->whereIn('order_id', $affectedOrderIdList)
                    ->with('order')
                    ->get()
                    ->map(fn (OrderPosDelivery $d): array => [
                        'order_number' => $d->order?->order_number,
                        'pos_status' => ctlEnumValue($d->order?->pos_status),
                        'delivery' => ctlFormatDelivery($d),
                    ])
                    ->values()
                    ->all();

                return [
                    'updated' => count($dueIds),
                    'deliveries' => $deliveries,
                ];
            })(),

            // Makes Paymob's real webhooks fail the signature check (as if they were lost) by
            // swapping the HMAC secret; `unblock` puts the saved secret back.
            'paymob-webhook' => (function () use ($args): array {
                $mode = ctlRequireArg($args, 0, 'block|unblock');
                $settings = app(SettingService::class);
                $key = PaymentSettingKey::PAYMOB_HMAC_SECRET;
                $saved = storage_path('app/e2e-paymob-hmac.saved');

                if ($mode === 'block') {
                    if (! is_file($saved)) {
                        file_put_contents($saved, (string) ($settings->get($key->value) ?? ''));
                    }
                    $settings->set($key, 'e2e-webhook-blocked-'.bin2hex(random_bytes(8)));

                    return ['blocked' => true];
                }

                if (is_file($saved)) {
                    $settings->set($key, (string) file_get_contents($saved));
                    unlink($saved);
                }

                return ['blocked' => false];
            })(),

            // Moves an order back in time so `payments:reconcile` (10 minutes to 48 hours) picks it up.
            'backdate-order' => (function () use ($args): array {
                $orderNumber = ctlRequireArg($args, 0, 'order_number');
                $minutes = (int) ($args[1] ?? 15);
                $order = Order::where('order_number', $orderNumber)->firstOrFail();
                Order::whereKey($order->id)->update(['created_at' => now()->subMinutes($minutes)]);

                return ctlFormatOrder($order->fresh());
            })(),

            'reconcile-payments' => (function (): array {
                $code = Artisan::call('payments:reconcile', ['--tenant' => 'e2e']);

                return ['exit_code' => $code, 'output' => mb_trim(Artisan::output())];
            })(),

            'webhook-replay' => (function () use ($args): array {
                $orderNumber = ctlRequireArg($args, 0, 'order_number');
                $flags = array_slice($args, 1);
                $badHmac = in_array('--bad-hmac', $flags, true);
                $refunded = in_array('--refunded', $flags, true);
                $failed = in_array('--failed', $flags, true);

                $settings = app(SettingService::class);
                $secretKey = (string) ($settings->get(PaymentSettingKey::PAYMOB_SECRET_KEY->value) ?? '');
                $hmacSecret = (string) ($settings->get(PaymentSettingKey::PAYMOB_HMAC_SECRET->value) ?? '');

                if ($secretKey === '' || $hmacSecret === '') {
                    return ['skipped' => 'no paymob keys'];
                }

                $order = Order::where('order_number', $orderNumber)->firstOrFail();
                $transaction = ctlBuildPaymobTransaction($order, $settings);
                if ($refunded) {
                    $transaction['id'] = (string) random_int(100000000, 999999999);
                    $transaction['is_refunded'] = true;
                    $transaction['pending'] = false;
                } elseif ($failed) {
                    $transaction['id'] = (string) random_int(100000000, 999999999);
                    $transaction['success'] = false;
                    $transaction['pending'] = false;
                }
                $hmac = ctlPaymobWebhookHmac($transaction, $hmacSecret);
                if ($badHmac) {
                    $hmac = ($hmac[0] === '0' ? '1' : '0').substr($hmac, 1);
                }

                $response = Http::withHeaders([
                    'Host' => 'e2e.localhost',
                    'Accept' => 'application/json',
                ])->timeout(15)->asJson()->post(
                    'http://127.0.0.1:8000/api/webhooks/paymob?hmac='.urlencode($hmac),
                    ['type' => 'TRANSACTION', 'obj' => $transaction],
                );

                return [
                    'order_number' => $order->order_number,
                    'bad_hmac' => $badHmac,
                    'http_status' => $response->status(),
                    'body' => $response->json() ?? $response->body(),
                    'payment_status' => ctlEnumValue($order->fresh()->payment_status),
                ];
            })(),

            'callback-url' => (function () use ($args): array {
                $orderNumber = ctlRequireArg($args, 0, 'order_number');
                $failed = in_array('--failed', array_slice($args, 1), true);

                $settings = app(SettingService::class);
                $hmacSecret = (string) ($settings->get(PaymentSettingKey::PAYMOB_HMAC_SECRET->value) ?? '');
                if ($hmacSecret === '') {
                    throw new RuntimeException('Paymob HMAC secret is not configured');
                }

                $order = Order::where('order_number', $orderNumber)->firstOrFail();
                $query = ctlPaymobCallbackQuery($order, $settings, $hmacSecret, success: ! $failed);
                $urlPath = '/orders/'.$order->id.'/payment/callback?'.http_build_query($query);

                return [
                    'order_id' => (int) $order->id,
                    'order_number' => $order->order_number,
                    'url_path' => $urlPath,
                    'query' => $query,
                ];
            })(),

            'payment-events' => (function () use ($args): array {
                $orderNumber = ctlRequireArg($args, 0, 'order_number');
                $order = Order::where('order_number', $orderNumber)->firstOrFail();
                $events = $order->merchant_order_id
                    ? PaymentEvent::query()
                        ->where('merchant_order_id', $order->merchant_order_id)
                        ->orderBy('id')
                        ->get()
                    : collect();

                return [
                    'order_number' => $order->order_number,
                    'merchant_order_id' => $order->merchant_order_id,
                    'payment_status' => ctlEnumValue($order->payment_status),
                    'transaction_id' => $order->transaction_id,
                    'count' => $events->count(),
                    'events' => $events->map(fn (PaymentEvent $e): array => [
                        'id' => (int) $e->id,
                        'gateway' => $e->gateway,
                        'transaction_id' => $e->transaction_id,
                        'merchant_order_id' => $e->merchant_order_id,
                        'event_type' => $e->event_type,
                        'amount_cents' => (int) $e->amount_cents,
                        'result' => $e->result,
                    ])->values()->all(),
                ];
            })(),

            'refund-order' => (function () use ($args): array {
                $orderNumber = ctlRequireArg($args, 0, 'order_number');
                $order = Order::where('order_number', $orderNumber)->firstOrFail();
                $transitioned = app(PaymentStateMachine::class)->transition(
                    $order,
                    PaymentStatus::REFUNDED,
                    ['transaction_id' => $order->transaction_id],
                    'paymob',
                );
                $fresh = $order->fresh();
                $eligibility = app(OrderDeliveryEligibility::class);

                return [
                    'transitioned' => $transitioned,
                    'order' => ctlFormatOrder($fresh),
                    'eligible' => $eligibility->isEligible($fresh),
                    'blocking_reason' => $eligibility->blockingReason($fresh),
                ];
            })(),

            'cancel-order' => (function () use ($args): array {
                $orderNumber = ctlRequireArg($args, 0, 'order_number');
                $order = Order::where('order_number', $orderNumber)->firstOrFail();
                $order->update(['status' => OrderStatus::CANCELLED]);
                $fresh = $order->fresh();
                $eligibility = app(OrderDeliveryEligibility::class);

                return [
                    'order' => ctlFormatOrder($fresh),
                    'eligible' => $eligibility->isEligible($fresh),
                    'blocking_reason' => $eligibility->blockingReason($fresh),
                ];
            })(),

            'delivery-eligibility' => (function () use ($args): array {
                $orderNumber = ctlRequireArg($args, 0, 'order_number');
                $order = Order::where('order_number', $orderNumber)->firstOrFail();
                $eligibility = app(OrderDeliveryEligibility::class);

                return [
                    'order_number' => $order->order_number,
                    'status' => ctlEnumValue($order->status),
                    'payment_status' => ctlEnumValue($order->payment_status),
                    'pos_status' => ctlEnumValue($order->pos_status),
                    'eligible' => $eligibility->isEligible($order),
                    'blocking_reason' => $eligibility->blockingReason($order),
                ];
            })(),

            'payment-recovery-check' => (function () use ($args): array {
                $orderNumber = ctlRequireArg($args, 0, 'order_number');
                $order = Order::where('order_number', $orderNumber)->firstOrFail();

                $scheduleExit = Artisan::call('schedule:run');
                $scheduledCommands = collect(app(ConsoleSchedule::class)->events())
                    ->map(fn ($event): string => (string) ($event->command ?? $event->description ?? 'closure'))
                    ->values()
                    ->all();

                $paymentCommands = collect(array_keys(Artisan::all()))
                    ->filter(fn (string $name): bool => str_contains($name, 'payment') || str_contains($name, 'paymob') || str_contains($name, 'webhook'))
                    ->values()
                    ->all();

                $paymobMethods = get_class_methods(PaymobService::class);
                $fresh = $order->fresh();

                return [
                    'order_number' => $fresh->order_number,
                    'payment_status' => ctlEnumValue($fresh->payment_status),
                    'pos_status' => ctlEnumValue($fresh->pos_status),
                    'schedule_run_exit' => $scheduleExit,
                    'scheduled_tasks' => $scheduledCommands,
                    'payment_artisan_commands' => $paymentCommands,
                    'paymob_service_methods' => $paymobMethods,
                ];
            })(),

            'branch-columns' => [
                'columns' => Schema::connection('tenant')->getColumnListing('branches'),
            ],

            'token' => (function (): array {
                $token = app(IntegrationTokenService::class)->get();
                if ($token === null) {
                    throw new RuntimeException('Integration token is not configured');
                }

                return ['token' => $token];
            })(),

            'pos-payload' => (function () use ($args): array {
                $orderNumber = ctlRequireArg($args, 0, 'order_number');
                $order = Order::where('order_number', $orderNumber)->firstOrFail();
                $order->loadMissing([
                    'user',
                    'guestUser.area.governorate',
                    'address.area.governorate',
                    'branch',
                    'items.product',
                    'items.variant',
                    'items.weightOptionValue',
                    'items.extras.extraOptionItem',
                    'items.components',
                ]);
                if (! $order->branch) {
                    throw new RuntimeException('Order does not have a branch assigned');
                }
                if (! $order->shift_id) {
                    $order->shift_id = app(OrderPOSService::class)->getShiftId($order->branch);
                }
                $payload = app(OrderPOSPayloadBuilderInterface::class)->build($order);

                return [
                    'order_number' => $order->order_number,
                    'url' => mb_rtrim((string) $order->branch->link, '/').'/api/web-orders/place-order',
                    'headers' => [
                        'Accept' => 'application/json',
                        'X-Api-Key' => (string) $order->branch->getAttribute('pos_api_key'),
                    ],
                    'payload' => $payload,
                ];
            })(),

            'resend' => (function () use ($args): array {
                $orderNumber = ctlRequireArg($args, 0, 'order_number');
                $order = Order::where('order_number', $orderNumber)->firstOrFail();
                $admin = User::where('email', 'store-admin@example.com')->where('is_admin', true)->firstOrFail();

                app(OrderDeliveryDispatcher::class)->request($order, $admin);
                ctlWaitForOrders([(int) $order->id]);

                $order->refresh();
                $delivery = OrderPosDelivery::where('order_id', $order->id)->first();

                return [
                    'order_number' => $order->order_number,
                    'pos_status' => ctlEnumValue($order->pos_status),
                    'delivery' => ctlFormatDelivery($delivery),
                ];
            })(),

            'meta-contents' => (function () use ($args): array {
                $orderNumber = ctlRequireArg($args, 0, 'order_number');
                $order = Order::where('order_number', $orderNumber)->with('items')->firstOrFail();
                $contents = OrderPurchaseContents::fromOrder($order);

                return [
                    'order_number' => $order->order_number,
                    'event_id' => OrderPurchaseContents::eventId((int) $order->id),
                    'content_ids' => $contents->contentIds,
                    'contents' => $contents->contents,
                    'num_items' => $contents->numItems,
                ];
            })(),

            'branch-key' => (function () use ($args): array {
                $branchId = (int) ctlRequireArg($args, 0, 'branch_id');
                $branch = Branch::findOrFail($branchId);
                if (array_key_exists(1, $args) && $args[1] !== '') {
                    $key = $args[1] === 'restore' ? (string) getenv('E2E_WEB_API_KEY') : $args[1];
                    $branch->forceFill(['pos_api_key' => $key])->save();
                    $branch->refresh();
                }

                return [
                    'branch_id' => (int) $branch->id,
                    'pos_api_key_set' => filled($branch->getAttribute('pos_api_key')),
                ];
            })(),

            'set-mapping' => (function () use ($args): array {
                $productId = (int) ctlRequireArg($args, 0, 'product_id');
                $posRef = ctlRequireArg($args, 1, 'pos_ref');
                $branchId = (isset($args[2]) && $args[2] !== '' && $args[2] !== 'null') ? (int) $args[2] : null;
                Product::findOrFail($productId);

                $mapping = ProductPosMapping::query()->updateOrCreate(
                    ['product_id' => $productId, 'variant_id' => null, 'extra_option_item_id' => null, 'branch_id' => $branchId],
                    ['pos_item_id' => $posRef]
                );

                return [
                    'id' => (int) $mapping->id,
                    'product_id' => (int) $mapping->product_id,
                    'branch_id' => $mapping->branch_id !== null ? (int) $mapping->branch_id : null,
                    'pos_item_id' => $mapping->pos_item_id,
                ];
            })(),

            'clear-mapping' => (function () use ($args): array {
                $productId = (int) ctlRequireArg($args, 0, 'product_id');
                $branchId = (isset($args[1]) && $args[1] !== '' && $args[1] !== 'null') ? (int) $args[1] : null;

                $query = ProductPosMapping::query()
                    ->where('product_id', $productId)
                    ->whereNull('variant_id')
                    ->whereNull('extra_option_item_id');

                if ($branchId !== null) {
                    $query->where('branch_id', $branchId);
                } else {
                    $query->whereNull('branch_id');
                }

                $deleted = $query->delete();

                return ['product_id' => $productId, 'branch_id' => $branchId, 'deleted' => $deleted];
            })(),

            'find-new-products' => (function (): array {
                $newProducts = app(PosCatalogDiff::class)->findNewProducts();

                return [
                    'count' => $newProducts->count(),
                    'items' => $newProducts->values()->all(),
                ];
            })(),

            'import-products' => (function () use ($args): array {
                $csv = ctlRequireArg($args, 0, 'pos_id_csv');
                $ids = array_values(array_filter(array_map('intval', explode(',', $csv)), fn (int $id): bool => $id > 0));
                if ($ids === []) {
                    throw new InvalidArgumentException('pos_id_csv must contain positive integers');
                }

                $res = app(PosProductImporter::class)->importProducts($ids);

                return [
                    'imported' => $res->count,
                    'failed' => $res->failedCount,
                    'errors' => $res->errors,
                ];
            })(),

            'delete-imported-product' => (function () use ($args): array {
                $posRef = ctlRequireArg($args, 0, 'pos_ref');
                $protectedRefs = ['E2E-ESPRESSO', 'E2E-LATTE', 'E2E-SIMPLE-COFFEE', 'E2E-EXTRA-MILK', 'E2E-JUICE', 'E2E-JUICE-L', 'E2E-WATER'];
                if (in_array($posRef, $protectedRefs, true)) {
                    throw new InvalidArgumentException("Refusing to delete core fixture mapping: {$posRef}");
                }

                $mapping = ProductPosMapping::where('pos_item_id', $posRef)->first();
                $productId = $mapping?->product_id;
                $deletedMappings = ProductPosMapping::where('pos_item_id', $posRef)->delete();
                $deletedProduct = 0;
                if ($productId && ! ProductPosMapping::where('product_id', $productId)->exists()) {
                    $product = Product::find($productId);
                    if ($product) {
                        $catId = $product->category_id;
                        $deletedProduct = (int) $product->delete();
                        if ($catId && ! Product::where('category_id', $catId)->exists()) {
                            Category::whereKey($catId)->delete();
                        }
                    }
                }

                return [
                    'pos_ref' => $posRef,
                    'deleted_mappings' => $deletedMappings,
                    'deleted_product' => $deletedProduct,
                ];
            })(),

            'reset-order-sync' => (function () use ($args): array {
                $orderNumber = ctlRequireArg($args, 0, 'order_number');
                $order = Order::where('order_number', $orderNumber)->firstOrFail();

                DB::connection('tenant')->transaction(function () use ($order): void {
                    $order->update([
                        'status' => OrderStatus::PENDING,
                        'pos_status' => OrderPosStatus::FAILED,
                        'pos_failure_reason' => 'E2E simulated lost response before ACK',
                    ]);
                    OrderStatusEvent::where('order_id', $order->id)->delete();
                    OrderPosDelivery::where('order_id', $order->id)->update([
                        'status' => OrderPosStatus::FAILED,
                        'last_error' => 'E2E simulated lost response before ACK',
                    ]);
                });

                return ctlFormatOrder($order->fresh());
            })(),

            default => throw new InvalidArgumentException("Unknown site ctl action: {$action}"),
        };

        ctlOut($result);
    } catch (Throwable $e) {
        ctlOut(['error' => $e->getMessage()], 1);
    }
});
