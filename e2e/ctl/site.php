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

use App\Models\Tenant;
use App\Models\User;
use App\Plugins\MetaMarketing\src\Capi\OrderPurchaseContents;
use App\Plugins\OrderManagement\src\Enums\OrderPosStatus;
use App\Plugins\OrderManagement\src\Models\Order;
use App\Plugins\OrderManagement\src\Services\IntegrationTokenService;
use App\Plugins\PaymentProcessing\src\Settings\PaymentSettingKey;
use App\Plugins\PosIntegration\src\Jobs\SendOrderToPosJob;
use App\Plugins\PosIntegration\src\Models\OrderPosDelivery;
use App\Plugins\PosIntegration\src\Models\OrderPosDeliveryAttempt;
use App\Plugins\PosIntegration\src\Services\OrderDeliveryDispatcher;
use App\Plugins\PosIntegration\src\Services\OrderPOSService;
use App\Plugins\PosIntegration\src\Services\POS\Contracts\OrderPOSPayloadBuilderInterface;
use App\Plugins\StoreSettings\src\Services\SettingService;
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
        'order_pos_delivery' => ctlFormatDelivery($delivery),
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

function ctlBuildPaymobTransaction(Order $order, SettingService $settings): array
{
    $raw = $order->payment_data;
    if (is_string($raw)) {
        $decoded = json_decode($raw, true);
        $raw = is_array($decoded) ? $decoded : null;
    }

    if (is_array($raw) && ! empty($raw)) {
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

            'webhook-replay' => (function () use ($args): array {
                $orderNumber = ctlRequireArg($args, 0, 'order_number');
                $badHmac = in_array('--bad-hmac', array_slice($args, 1), true);

                $settings = app(SettingService::class);
                $secretKey = (string) ($settings->get(PaymentSettingKey::PAYMOB_SECRET_KEY->value) ?? '');
                $hmacSecret = (string) ($settings->get(PaymentSettingKey::PAYMOB_HMAC_SECRET->value) ?? '');

                if ($secretKey === '' || $hmacSecret === '') {
                    return ['skipped' => 'no paymob keys'];
                }

                $order = Order::where('order_number', $orderNumber)->firstOrFail();
                $transaction = ctlBuildPaymobTransaction($order, $settings);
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

            default => throw new InvalidArgumentException("Unknown site ctl action: {$action}"),
        };

        ctlOut($result);
    } catch (Throwable $e) {
        ctlOut(['error' => $e->getMessage()], 1);
    }
});
