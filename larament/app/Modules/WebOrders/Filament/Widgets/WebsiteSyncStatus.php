<?php

namespace App\Modules\WebOrders\Filament\Widgets;

use App\Modules\WebOrders\Services\WebsiteSyncQueue;
use Filament\Notifications\Notification;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/**
 * Health of the queue of updates the POS owes the website (ADR 0002): how many
 * are waiting, how many gave up, the last error, and «إعادة المحاولة الآن».
 * Shown only while something is waiting, failed or the sync is paused.
 */
class WebsiteSyncStatus extends BaseWidget
{
    protected static bool $isLazy = false;

    protected ?string $pollingInterval = '30s';

    public static function canView(): bool
    {
        $queue = app(WebsiteSyncQueue::class);

        return $queue->isPaused() || $queue->pendingCount() > 0 || $queue->failedCount() > 0;
    }

    public function getHeading(): string
    {
        return 'مزامنة حالات الطلبات مع الموقع';
    }

    protected function getStats(): array
    {
        $queue = app(WebsiteSyncQueue::class);
        $paused = $queue->pausedReason();

        return [
            Stat::make('تحديثات بانتظار الإرسال', (string) $queue->pendingCount())
                ->description($paused !== null ? WebsiteSyncQueue::PAUSED_MESSAGE : 'تُرسل تلقائياً كل دقيقة')
                ->color($paused !== null ? 'danger' : 'warning'),
            Stat::make('تحديثات تعذر إرسالها', (string) $queue->failedCount())
                ->description($queue->lastError() ?? 'لا توجد أخطاء')
                ->color($queue->failedCount() > 0 ? 'danger' : 'success'),
            Stat::make('إعادة المحاولة الآن', '↻')
                ->description('إرسال كل التحديثات المنتظرة الآن')
                ->color('primary')
                ->extraAttributes([
                    'class' => 'cursor-pointer',
                    'wire:click' => 'retryNow',
                    'data-testid' => 'website-sync-retry-now',
                ]),
        ];
    }

    public function retryNow(): void
    {
        $queue = app(WebsiteSyncQueue::class);
        $queue->resume();
        $sent = $queue->sendDue();

        $paused = $queue->pausedReason();
        $notification = Notification::make();

        if ($paused !== null) {
            $notification->title($paused)->danger()->send();

            return;
        }

        $notification->title("تم إرسال {$sent} تحديث إلى الموقع")->success()->send();
    }
}
