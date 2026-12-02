<?php

namespace App\Modules\WebOrders\Services;

use App\Enums\ReturnStatus;
use App\Enums\SettingKey;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderReturn;
use App\Models\OrderReturnItem;
use App\Modules\WebOrders\Jobs\SendWebsiteSyncJob;
use App\Modules\WebOrders\Models\WebsiteSyncItem;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sends the updates the POS owes the website (ADR 0002).
 *
 * - The cashier's change always commits first; the update is queued after.
 * - Each send reads the CURRENT website URL and token from settings, so fixing
 *   a typo in the URL redirects everything still waiting.
 * - Configuration errors (unknown host, bad token, wrong URL) pause the whole
 *   queue instead of using up retries; saving the settings resumes it.
 * - Network errors and 5xx answers are retried after 1, 5 and 15 minutes, then
 *   hourly, for 24 hours.
 * - Items of one order go out in order: a later status waits for the earlier one.
 */
class WebsiteSyncQueue
{
    public const PAUSE_CACHE_KEY = 'website_sync.paused';

    private const PROBE_CACHE_KEY = 'website_sync.probed';

    private const PROBE_EVERY_MINUTES = 15;

    public const PAUSED_MESSAGE = 'مزامنة الموقع متوقفة – راجع رابط الموقع ورمز الربط';

    public const GAVE_UP_MESSAGE = 'تعذر إرسال التحديث إلى الموقع خلال 24 ساعة.';

    /** Seconds to wait after the 1st, 2nd and 3rd failure; then hourly. */
    private const RETRY_DELAYS = [60, 300, 900];

    private const HOURLY = 3600;

    private const GIVE_UP_AFTER_HOURS = 24;

    /**
     * Queue a status update for the website, after the current transaction commits.
     */
    public function enqueueStatus(Order $order): void
    {
        $this->enqueue($order->id, WebsiteSyncItem::KIND_STATUS, [
            'orderNumber' => $order->order_number,
            'status' => $order->status->value,
        ]);
    }

    /**
     * Queue a return for the website. «full» once nothing is left on the order
     * (also when earlier partial returns add up to everything).
     */
    public function enqueueReturn(Order $order, OrderReturn $orderReturn): void
    {
        $orderReturn->loadMissing('items.orderItem.product');

        $lines = $orderReturn->items
            ->filter(fn (OrderReturnItem $item): bool => $item->order_item_id !== null)
            ->map(fn (OrderReturnItem $item): array => [
                'name' => (string) ($item->orderItem?->product?->name ?? ''),
                'productRef' => $item->orderItem?->product?->product_ref,
                'quantity' => (float) $item->quantity,
                'amount' => (float) $item->refund_amount,
            ])
            ->values()
            ->all();

        $this->enqueue($order->id, WebsiteSyncItem::KIND_RETURN, [
            'orderNumber' => $order->order_number,
            'returnId' => (string) ($orderReturn->uuid ?: $orderReturn->id),
            'type' => $order->return_status === ReturnStatus::FULL_RETURN ? 'full' : 'partial',
            'refundAmount' => (float) $orderReturn->total_refund,
            'lines' => $lines,
        ]);
    }

    /**
     * Queue the cashier's change to an accepted cash order: the website takes the
     * POS totals (ADR 0001). The id makes a resend apply once.
     */
    public function enqueueUpdate(Order $order): void
    {
        $order->loadMissing('items.product');

        $lines = $order->items->map(fn (OrderItem $item): array => [
            'name' => (string) ($item->product?->name ?? ''),
            'productRef' => $item->product?->product_ref,
            'quantity' => (float) $item->quantity,
            'price' => (float) $item->price,
            'total' => (float) $item->total,
            'notes' => $item->notes,
        ])->values()->all();

        $this->enqueue($order->id, WebsiteSyncItem::KIND_UPDATE, [
            'orderNumber' => $order->order_number,
            'updateId' => (string) Str::uuid(),
            'subTotal' => (float) $order->sub_total,
            'discount' => max(0.0, (float) $order->discount),
            'total' => (float) $order->total,
            'lines' => $lines,
        ]);
    }

    /**
     * Queue a price or on/off change of one POS item (ADR 0003). Only the
     * products-source POS sends these; see WebsiteCatalogPush.
     */
    public function enqueueCatalog(string $productRef, ?float $price, ?bool $isActive): void
    {
        $this->enqueue(null, WebsiteSyncItem::KIND_CATALOG, [
            'items' => [array_filter([
                'productRef' => $productRef,
                'price' => $price,
                'isActive' => $isActive,
            ], fn (mixed $value): bool => $value !== null)],
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function enqueue(?int $orderId, string $kind, array $payload): void
    {
        DB::afterCommit(function () use ($orderId, $kind, $payload): void {
            WebsiteSyncItem::query()->create([
                'order_id' => $orderId,
                'kind' => $kind,
                'payload' => $payload,
                'state' => WebsiteSyncItem::STATE_PENDING,
                'next_attempt_at' => now(),
            ]);

            SendWebsiteSyncJob::dispatchAfterResponse();
        });
    }

    public function pausedReason(): ?string
    {
        $reason = Cache::get(self::PAUSE_CACHE_KEY);

        return is_string($reason) && $reason !== '' ? $reason : null;
    }

    public function isPaused(): bool
    {
        return $this->pausedReason() !== null;
    }

    /**
     * Resume after the website settings were saved: everything pending goes out now.
     */
    public function resume(): void
    {
        Cache::forget(self::PAUSE_CACHE_KEY);
        Cache::forget(self::PROBE_CACHE_KEY);

        WebsiteSyncItem::query()
            ->where('state', WebsiteSyncItem::STATE_PENDING)
            ->update(['next_attempt_at' => now()]);

        SendWebsiteSyncJob::dispatchAfterResponse();
    }

    public function pendingCount(): int
    {
        return WebsiteSyncItem::query()->where('state', WebsiteSyncItem::STATE_PENDING)->count();
    }

    public function failedCount(): int
    {
        return WebsiteSyncItem::query()->where('state', WebsiteSyncItem::STATE_FAILED)->count();
    }

    public function lastError(): ?string
    {
        $error = WebsiteSyncItem::query()
            ->whereIn('state', [WebsiteSyncItem::STATE_PENDING, WebsiteSyncItem::STATE_FAILED])
            ->whereNotNull('last_error')
            ->latest('updated_at')
            ->value('last_error');

        return is_string($error) ? $error : null;
    }

    /**
     * Send every due item, oldest first, one order at a time in order.
     *
     * @return int how many items were sent
     */
    public function sendDue(bool $probeNow = false): int
    {
        if ($this->isPaused() && ! $this->probeWhilePaused($probeNow)) {
            return 0;
        }

        $lock = Cache::lock('website_sync.sending', 120);
        if (! $lock->get()) {
            return 0;
        }

        try {
            return $this->sendDueLocked();
        } finally {
            $lock->release();
        }
    }

    /**
     * While paused, test the current settings every 15 minutes (or now when
     * asked): a website that was only unreachable for a while (outage, DNS)
     * resumes on its own; a real configuration error stays paused until the
     * settings are fixed.
     */
    private function probeWhilePaused(bool $probeNow): bool
    {
        if (! $probeNow && Cache::has(self::PROBE_CACHE_KEY)) {
            return false;
        }

        Cache::put(self::PROBE_CACHE_KEY, true, now()->addMinutes(self::PROBE_EVERY_MINUTES));

        $error = app(WebsiteConnectionTester::class)->verify(
            (string) setting(SettingKey::WEBSITE_URL),
            (string) setting(SettingKey::WEBSITE_INTEGRATION_TOKEN),
        );

        if ($error !== null) {
            Cache::forever(self::PAUSE_CACHE_KEY, $error);

            return false;
        }

        Cache::forget(self::PAUSE_CACHE_KEY);
        WebsiteSyncItem::query()
            ->where('state', WebsiteSyncItem::STATE_PENDING)
            ->update(['next_attempt_at' => now()]);

        return true;
    }

    private function sendDueLocked(): int
    {
        $sent = 0;
        $waitingOrders = [];

        $items = WebsiteSyncItem::query()
            ->where('state', WebsiteSyncItem::STATE_PENDING)
            ->orderBy('id')
            ->limit(500)
            ->get();

        foreach ($items as $item) {
            $orderKey = $item->order_id !== null ? 'order-'.$item->order_id : 'item-'.$item->id;
            if (isset($waitingOrders[$orderKey])) {
                continue; // an earlier update of this order is still waiting
            }

            if ($item->next_attempt_at !== null && $item->next_attempt_at->isFuture()) {
                $waitingOrders[$orderKey] = true;

                continue;
            }

            $outcome = $this->send($item);

            if ($outcome === 'config') {
                return $sent; // queue paused: stop this run
            }

            if ($outcome === 'sent') {
                $sent++;

                continue; // the next update of this order may go now
            }

            if ($outcome === 'transient') {
                $waitingOrders[$orderKey] = true;
            }
        }

        return $sent;
    }

    /**
     * @return 'sent'|'config'|'transient'|'rejected'
     */
    private function send(WebsiteSyncItem $item): string
    {
        $websiteUrl = rtrim((string) setting(SettingKey::WEBSITE_URL), '/');
        $token = (string) setting(SettingKey::WEBSITE_INTEGRATION_TOKEN);

        if ($websiteUrl === '') {
            return $this->pause($item, 'رابط الموقع غير مضبوط في الإعدادات.');
        }

        try {
            $request = Http::connectTimeout(3)->timeout(10)->acceptJson();
            if ($token !== '') {
                $request = $request->withToken($token);
            }

            $path = WebsiteSyncItem::PATHS[$item->kind] ?? WebsiteSyncItem::PATHS[WebsiteSyncItem::KIND_STATUS];
            $response = $request->post($websiteUrl.$path, $item->payload);
        } catch (ConnectionException $e) {
            if ($this->isUnknownHost($e)) {
                return $this->pause($item, 'تعذر الوصول للموقع: الرابط غير صحيح.');
            }

            return $this->retryLater($item, 'تعذر الاتصال بالموقع.');
        } catch (Throwable $e) {
            Log::error('Website sync send failed', ['item_id' => $item->id, 'error' => $e->getMessage()]);

            return $this->retryLater($item, 'تعذر الاتصال بالموقع.');
        }

        return $this->handleResponse($item, $response);
    }

    /**
     * @return 'sent'|'config'|'transient'|'rejected'
     */
    private function handleResponse(WebsiteSyncItem $item, Response $response): string
    {
        $status = $response->status();

        if ($response->successful()) {
            $item->update([
                'state' => WebsiteSyncItem::STATE_SENT,
                'attempts' => $item->attempts + 1,
                'sent_at' => now(),
                'last_error' => null,
            ]);

            return 'sent';
        }

        if (in_array($status, [401, 403], true)) {
            return $this->pause($item, 'رمز الربط غير صحيح.');
        }

        // The website answers its own 404 in JSON («الطلب غير موجود»): the order is
        // unknown there, so retrying cannot help. Any other 404 means a wrong URL.
        if ($status === 404 && ! is_array($response->json())) {
            return $this->pause($item, 'تعذر الوصول للموقع: الرابط غير صحيح.');
        }

        if (in_array($status, [404, 409, 422], true)) {
            $message = is_array($response->json()) ? (string) ($response->json('message') ?? '') : '';
            $item->update([
                'state' => WebsiteSyncItem::STATE_FAILED,
                'attempts' => $item->attempts + 1,
                'next_attempt_at' => null,
                'last_error' => mb_substr('رفض الموقع التحديث: '.($message !== '' ? $message : (string) $status), 0, 500),
            ]);

            return 'rejected';
        }

        return $this->retryLater($item, 'استجابة غير متوقعة من الموقع ('.$status.').');
    }

    /**
     * @return 'config'
     */
    private function pause(WebsiteSyncItem $item, string $reason): string
    {
        Cache::forever(self::PAUSE_CACHE_KEY, $reason);
        Cache::put(self::PROBE_CACHE_KEY, true, now()->addMinutes(self::PROBE_EVERY_MINUTES));

        // A configuration error does not count against the item's retries.
        $item->update(['last_error' => $reason]);

        Log::warning('Website sync paused', ['reason' => $reason]);

        return 'config';
    }

    /**
     * @return 'transient'
     */
    private function retryLater(WebsiteSyncItem $item, string $reason): string
    {
        $attempts = $item->attempts + 1;
        $giveUpAt = Carbon::parse($item->created_at)->addHours(self::GIVE_UP_AFTER_HOURS);
        $delay = self::RETRY_DELAYS[$attempts - 1] ?? self::HOURLY;
        $next = now()->addSeconds($delay);

        if ($next->greaterThan($giveUpAt)) {
            $item->update([
                'state' => WebsiteSyncItem::STATE_FAILED,
                'attempts' => $attempts,
                'next_attempt_at' => null,
                'last_error' => self::GAVE_UP_MESSAGE,
            ]);

            return 'transient';
        }

        $item->update([
            'attempts' => $attempts,
            'next_attempt_at' => $next,
            'last_error' => $reason,
        ]);

        return 'transient';
    }

    private function isUnknownHost(ConnectionException $e): bool
    {
        $message = mb_strtolower($e->getMessage());

        return str_contains($message, 'could not resolve host')
            || str_contains($message, 'curl error 6')
            || str_contains($message, 'name or service not known')
            || str_contains($message, 'no such host');
    }
}
