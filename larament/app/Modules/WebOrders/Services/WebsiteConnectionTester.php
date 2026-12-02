<?php

namespace App\Modules\WebOrders\Services;

use App\Core\Contracts\WebsiteLink;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * «اختبار الاتصال»: asks the website's status endpoint about an order that
 * cannot exist. A JSON 404 («الطلب غير موجود») proves the URL is the website
 * and the token is accepted; 401/403 means a wrong token; anything else means
 * the URL does not reach the website (ADR 0002).
 */
class WebsiteConnectionTester implements WebsiteLink
{
    private const PROBE_ORDER_NUMBER = '__pos_connection_test__';

    public function __construct(private readonly WebsiteSyncQueue $queue) {}

    public function verify(string $websiteUrl, string $token): ?string
    {
        $websiteUrl = rtrim(trim($websiteUrl), '/');
        if ($websiteUrl === '') {
            return self::UNREACHABLE;
        }

        try {
            $request = Http::connectTimeout(3)->timeout(8)->acceptJson();
            if ($token !== '') {
                $request = $request->withToken($token);
            }

            $response = $request->post($websiteUrl.'/api/order-status', [
                'orderNumber' => self::PROBE_ORDER_NUMBER,
                'status' => 'processing',
            ]);
        } catch (ConnectionException) {
            return self::UNREACHABLE;
        } catch (Throwable) {
            return self::UNREACHABLE;
        }

        if (in_array($response->status(), [401, 403], true)) {
            return self::BAD_TOKEN;
        }

        // The website accepted the token and answered in JSON about the made-up order:
        // 404 «الطلب غير موجود» from the controller, or 422 «رقم الطلب غير موجود» from its
        // validation (the order-number rule runs before the controller).
        if (in_array($response->status(), [404, 422], true) && is_array($response->json())) {
            return null;
        }

        return $response->successful() ? null : self::UNREACHABLE;
    }

    public function settingsSaved(): void
    {
        $this->queue->resume();
    }
}
