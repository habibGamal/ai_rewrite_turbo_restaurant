<?php

namespace App\Modules\WebOrders\Jobs;

use App\Modules\WebOrders\Services\WebsiteSyncQueue;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Sends the due website updates; the scheduler runs the same work every minute as a backstop. */
class SendWebsiteSyncJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public function handle(WebsiteSyncQueue $queue): void
    {
        $queue->sendDue();
    }
}
