<?php

namespace App\Modules\WebOrders\Console;

use App\Modules\WebOrders\Services\WebsiteSyncQueue;
use Illuminate\Console\Command;

class SendWebsiteSyncCommand extends Command
{
    protected $signature = 'website-sync:send';

    protected $description = 'Send the order updates the POS owes the linked website (status changes queued by the cashier)';

    public function handle(WebsiteSyncQueue $queue): int
    {
        $sent = $queue->sendDue();
        $paused = $queue->pausedReason();

        $this->info("Sent {$sent} website update(s).".($paused !== null ? ' Paused: '.$paused : ''));

        return self::SUCCESS;
    }
}
