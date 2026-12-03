<?php

namespace App\Services\HistoryImport;

use App\Models\PlatformConnection;
use App\Sync\BackfillService;
use Carbon\Carbon;
use RuntimeException;

final class Pusher
{
    public function __construct(
        private readonly BackfillService $backfill,
    ) {}

    /**
     * @return array{queued: int, from: string, to: string}
     */
    public function push(string $run): array
    {
        $logPath = HistoryImportHelper::resolveRunLogPath($run);
        $log = HistoryImportHelper::readRunLog($run);

        if ($log === null) {
            throw new RuntimeException("سجل التشغيل «{$run}» غير موجود.");
        }

        if (! empty($log['rolled_back_at'])) {
            throw new RuntimeException('لا يمكن إرسال عملية استيراد تم التراجع عنها.');
        }

        if (! empty($log['pushed_at'])) {
            throw new RuntimeException('تم إرسال عملية الاستيراد هذه إلى المنصة المركزية مسبقًا.');
        }

        $connection = PlatformConnection::active();
        if (! $connection instanceof PlatformConnection) {
            throw new RuntimeException('لا يوجد اتصال نشط بالمنصة المركزية.');
        }

        $fromStr = $log['date_range']['from'] ?? null;
        $toStr = $log['date_range']['to'] ?? null;

        if (! is_string($fromStr) || ! is_string($toStr) || $fromStr === '' || $toStr === '') {
            throw new RuntimeException('لا يحتوي سجل التشغيل على نطاق زمني صالح للإرسال.');
        }

        $from = Carbon::createFromFormat('Y-m-d', $fromStr, HistoryImportHelper::TIMEZONE)->startOfDay();
        $to = Carbon::createFromFormat('Y-m-d', $toStr, HistoryImportHelper::TIMEZONE)->endOfDay();

        // The platform needs the catalog (including products created by --create-missing) first.
        $this->backfill->queueCatalog($connection);

        $queued = $this->backfill->queueRange($from, $to, $connection);

        $log['pushed_at'] = Carbon::now(HistoryImportHelper::TIMEZONE)->toIso8601String();
        $log['queued_documents'] = $queued;
        file_put_contents($logPath, json_encode($log, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        return [
            'queued' => $queued,
            'from' => $fromStr,
            'to' => $toStr,
        ];
    }
}
