<?php

namespace App\Console\Commands;

use App\Services\Repairs\LostOrderItemsRebuildService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class RebuildLostOrderItemsCommand extends Command
{
    protected $signature = 'orders:rebuild-lost-items
        {--from= : First order date to check (Y-m-d)}
        {--to= : Last order date to check (Y-m-d)}
        {--logs= : Folder of the shift log files (default storage/logs/shifts)}
        {--apply : Recreate the deleted products and insert the rebuilt lines}';

    protected $description = 'Preview or rebuild order lines that were lost when their product was deleted, using the shift logs';

    public function handle(LostOrderItemsRebuildService $service): int
    {
        $from = $this->option('from') ? Carbon::parse((string) $this->option('from')) : null;
        $to = $this->option('to') ? Carbon::parse((string) $this->option('to')) : null;
        $logs = $this->option('logs') ? (string) $this->option('logs') : null;

        $plan = $service->plan($from, $to, $logs);

        $report = 'repairs/lost-order-items/'.now()->format('Ymd-His').'-'.Str::lower(Str::random(6)).'.json';
        Storage::disk('local')->put($report, json_encode($plan, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        $this->info('Products to recreate (inactive): '.count($plan['products']));
        $this->table(['ID', 'Name', 'Price', 'Unit cost', 'Orders', 'Quantity'], array_map(fn (array $p): array => [
            $p['id'], $p['name'], $p['price'], $p['cost'], $p['orders'], $p['quantity'],
        ], $plan['products']));

        $missing = array_sum(array_column($plan['orders'], 'missing_total'));
        $this->info('Orders that can be rebuilt: '.count($plan['orders']).' (lines worth '.number_format($missing, 2).')');
        $this->table(['Order', 'No.', 'Date', 'Sub total', 'Rebuilt lines'], array_map(fn (array $o): array => [
            $o['order_id'], $o['order_number'], $o['date'], $o['sub_total'],
            implode(' | ', array_map(fn (array $l): string => "{$l['name']} x{$l['quantity']} @ {$l['unit_price']}", $o['lines'])),
        ], array_slice($plan['orders'], 0, 50)));

        if ($plan['unresolved'] !== []) {
            $this->warn('Orders that cannot be rebuilt automatically: '.count($plan['unresolved']));
            $this->table(['Order', 'No.', 'Date', 'Missing', 'Reason'], array_map(fn (array $o): array => [
                $o['order_id'], $o['order_number'], $o['date'], $o['missing_total'], $o['reason'],
            ], array_slice($plan['unresolved'], 0, 50)));
        }

        $this->line("Full preview saved to local storage: {$report}");

        if (! $this->option('apply')) {
            $this->comment('Preview only. Nothing was changed. Run again with --apply to rebuild.');

            return self::SUCCESS;
        }

        if ($plan['orders'] === []) {
            $this->info('Nothing to rebuild.');

            return self::SUCCESS;
        }

        $result = $service->apply($plan);
        $this->info("Recreated {$result['products']} products and inserted {$result['lines']} order lines.");
        $this->comment('Next: resend the affected period to the platform from «ربط المنصة» → «إعادة إرسال فترة».');

        return self::SUCCESS;
    }
}
