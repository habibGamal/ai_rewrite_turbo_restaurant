<?php

namespace App\Services\CloudBackup;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Talks to the turbo-agent installed on the shop machine through its local
 * HTTP API (backup protocol v1.3, section 9.2): loopback only, Bearer key
 * read from a file the agent creates. The agent forwards the requests to the
 * management server; this class never changes backup settings itself.
 */
class TurboAgentClient
{
    public const MESSAGE_NOT_INSTALLED = 'برنامج النسخ الاحتياطي غير مثبت على هذا الجهاز';

    public const MESSAGE_NOT_RUNNING = 'برنامج النسخ الاحتياطي لا يعمل';

    public const MESSAGE_SERVER_UNREACHABLE = 'تعذّر الاتصال بخادم الإدارة';

    public const MESSAGE_BUSY = 'يوجد أمر مماثل قيد التنفيذ';

    public const MESSAGE_UNAUTHORIZED = 'مفتاح الاتصال ببرنامج النسخ الاحتياطي غير صالح';

    /**
     * @return array<string, mixed> agent_version, connected, server_url, backup, last_verify
     */
    public function status(): array
    {
        return $this->decode($this->send('get', '/local/v1/status'));
    }

    /**
     * @return string the command id
     */
    public function enable(int $intervalMinutes, string $by): string
    {
        return $this->command('/local/v1/backup/enable', ['interval_minutes' => $intervalMinutes, 'by' => $by]);
    }

    public function disable(string $by): string
    {
        return $this->command('/local/v1/backup/disable', ['by' => $by]);
    }

    public function backupNow(string $by): string
    {
        return $this->command('/local/v1/backup/now', ['by' => $by]);
    }

    public function verifyNow(string $by): string
    {
        return $this->command('/local/v1/backup/verify', ['by' => $by]);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function command(string $path, array $body): string
    {
        $data = $this->decode($this->send('post', $path, $body));

        return (string) ($data['command_id'] ?? '');
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function send(string $method, string $path, array $body = []): Response
    {
        $key = $this->key();
        $request = $this->request($key);

        try {
            $response = $method === 'get'
                ? $request->get($path)
                : $request->post($path, $body);
        } catch (ConnectionException) {
            throw new CloudBackupException(self::MESSAGE_NOT_RUNNING, 'not_running');
        }

        if ($response->successful()) {
            return $response;
        }

        $error = (string) $response->json('error', '');

        throw match (true) {
            $response->status() === 401 => new CloudBackupException(self::MESSAGE_UNAUTHORIZED, 'unauthorized', 401),
            $response->status() === 409 => new CloudBackupException(self::MESSAGE_BUSY, 'busy', 409),
            $response->status() === 503 && $error === 'server_unreachable' => new CloudBackupException(self::MESSAGE_SERVER_UNREACHABLE, 'server_unreachable', 503),
            default => new CloudBackupException(
                'رفض النظام الطلب'.($error !== '' ? ' ('.$error.')' : '').' [رمز '.$response->status().']',
                'rejected',
                $response->status(),
            ),
        };
    }

    private function request(string $key): PendingRequest
    {
        $timeout = max(1, (int) config('services.turbo_agent.timeout', 5));

        return Http::baseUrl(rtrim((string) config('services.turbo_agent.base_url', 'http://127.0.0.1:47200'), '/'))
            ->withToken($key)
            ->acceptJson()
            ->asJson()
            ->connectTimeout(2)
            ->timeout($timeout);
    }

    private function key(): string
    {
        $path = (string) config('services.turbo_agent.key_path', '/etc/turbo-agent/local.key');
        $key = is_file($path) && is_readable($path) ? @file_get_contents($path) : false;
        $key = $key === false ? '' : trim($key);

        if ($key === '') {
            throw new CloudBackupException(self::MESSAGE_NOT_INSTALLED, 'not_installed');
        }

        return $key;
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(Response $response): array
    {
        $data = $response->json();

        return is_array($data) ? $data : [];
    }
}
