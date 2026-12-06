<?php

namespace App\Services\ShiftTransfer;

use App\Models\Order;
use App\Models\OrderReturn;
use App\Services\InventoryDailyAggregationService;
use Illuminate\Support\Facades\DB;

/**
 * The stock side of a shift split or an order move: which stock movements and
 * documents change their business date, and the daily rows that follow.
 *
 * Quantities never change: the live stock in `inventory_items` is not touched,
 * and every movement keeps its quantity. Only the day a movement is counted in
 * moves, and the stock days (see {@see StockDayRebuilder}) are recomputed.
 *
 * Both operations return a «stock» summary for the preview and an optional
 * warning. When the stock part cannot be done safely it is skipped as a whole
 * and nothing about stock changes.
 */
final class StockDayTransfer
{
    /** Documents that carry their own business date, set when they are created. */
    public const DOCUMENT_TABLES = [
        'purchase_invoices',
        'return_purchase_invoices',
        'wastes',
        'stock_issues',
        'stock_transfers',
        'stocktakings',
        'manufacturing_orders',
    ];

    public function __construct(private readonly StockDayRebuilder $rebuilder) {}

    /**
     * Give everything of the stock day $from created at or after the cut to the
     * day $to: its movements (every reason) and its documents. The first day then
     * ends with what the movements before the cut leave, the second opens with
     * that and ends where the first used to end.
     *
     * @return array{stock: array<string, mixed>, warning: string|null}
     */
    public function split(string $from, string $to, string $cutSql, TransferLedger $ledger): array
    {
        if ($to <= $from) {
            return $this->none();
        }

        $days = DB::table(StockDayRebuilder::TABLE)->whereDate('date', $from)->get();
        if ($days->isEmpty()) {
            return $this->skipped("لا توجد سجلات مخزون يومية بتاريخ {$from}، لذا سيبقى تاريخ المخزون دون تغيير.");
        }

        $clash = DB::table(StockDayRebuilder::TABLE)->whereDate('date', '>', $from)->whereDate('date', '<=', $to)->exists();
        if ($clash) {
            return $this->skipped('يوجد يوم مخزون بالتاريخ نفسه، لذا سيبقى تاريخ المخزون دون تغيير.');
        }

        $movements = DB::table('inventory_item_movements')
            ->whereDate('business_date', $from)
            ->where('created_at', '>=', $cutSql)
            ->get(['id', 'business_date', 'product_id', 'warehouse_id']);

        $pairs = $this->pairs($days->concat($movements));
        $residuals = $this->rebuilder->residuals($pairs, $from, $from);

        $this->redate('inventory_item_movements', $movements->all(), $to, $ledger);

        $documents = 0;
        foreach (self::DOCUMENT_TABLES as $table) {
            $rows = DB::table($table)->whereDate('business_date', $from)->where('created_at', '>=', $cutSql)->get(['id', 'business_date']);
            $this->redate($table, $rows->all(), $to, $ledger);
            $documents += $rows->count();
        }

        $this->openNextDay($days->all(), $pairs, $to, $cutSql, $ledger);
        $this->rebuilder->rebuild($pairs, $from, $to, $residuals, $ledger);

        $ledger->rememberStockDate($from);
        $ledger->rememberStockDate($to);

        $count = $movements->count();

        return [
            'stock' => ['status' => 'split', 'from' => [$from], 'to' => $to, 'movements' => $count, 'documents' => $documents, 'days' => [$from, $to]],
            'warning' => "قُسِّم يوم المخزون أيضًا: أُعيد تأريخ {$count} حركة مخزون و{$documents} مستندًا من {$from} إلى {$to}، وأُعيد حساب أرصدة اليومين. كميات المخزون الحالية لم تتغير.",
        ];
    }

    /**
     * Count the stock movements of the moved orders (their sale and the stock
     * returned by their returns) in the stock day of the receiving shift, then
     * recompute every day from the earliest to the latest date involved.
     *
     * @param  list<int>  $orderIds
     * @return array{stock: array<string, mixed>, warning: string|null}
     */
    public function moveOrders(array $orderIds, ?string $toDate, TransferLedger $ledger): array
    {
        if ($toDate === null) {
            return $this->none();
        }

        $returnIds = DB::table('order_returns')->whereIn('order_id', $orderIds)->pluck('id')->map(fn ($id): int => (int) $id)->all();

        $movements = collect();
        foreach ([[(new Order)->getMorphClass(), $orderIds], [(new OrderReturn)->getMorphClass(), $returnIds]] as [$type, $ids]) {
            foreach (array_chunk($ids, 500) as $chunk) {
                $movements = $movements->concat(DB::table('inventory_item_movements')
                    ->where('referenceable_type', $type)
                    ->whereIn('referenceable_id', $chunk)
                    ->whereDate('business_date', '<>', $toDate)
                    ->get(['id', 'business_date', 'product_id', 'warehouse_id']));
            }
        }

        if ($movements->isEmpty()) {
            return $this->none();
        }

        $dates = $movements->map(fn (\stdClass $m): string => substr((string) $m->business_date, 0, 10))->push($toDate)->unique()->sort()->values();
        $first = (string) $dates->first();
        $last = (string) $dates->last();
        $pairs = $this->pairs($movements);

        // Every involved pair needs its daily row on every date it touches.
        $existing = DB::table(StockDayRebuilder::TABLE)
            ->whereIn('product_id', array_unique(array_column($pairs, 0)))
            ->whereDate('date', '>=', $first)
            ->whereDate('date', '<=', $last)
            ->get(['product_id', 'warehouse_id', 'date'])
            ->mapWithKeys(fn (\stdClass $d): array => [$d->product_id.':'.$d->warehouse_id.':'.substr((string) $d->date, 0, 10) => true]);
        $needed = $movements
            ->map(fn (\stdClass $m): array => [$m->product_id.':'.$m->warehouse_id.':'.substr((string) $m->business_date, 0, 10), $m->product_id.':'.$m->warehouse_id.':'.$toDate])
            ->flatten()
            ->unique();
        if ($needed->contains(fn (string $key): bool => ! $existing->has($key))) {
            return $this->skipped('لا توجد سجلات مخزون يومية لجميع التواريخ المعنية، لذا سيبقى تاريخ المخزون دون تغيير.');
        }

        $residuals = $this->rebuilder->residuals($pairs, $first, $last);
        $this->redate('inventory_item_movements', $movements->all(), $toDate, $ledger);
        $this->rebuilder->rebuild($pairs, $first, $last, $residuals, $ledger);

        foreach ($dates as $date) {
            $ledger->rememberStockDate($date);
        }

        $count = $movements->count();
        $from = $dates->reject(fn (string $date): bool => $date === $toDate)->values()->all();

        return [
            'stock' => ['status' => 'moved', 'from' => $from, 'to' => $toDate, 'movements' => $count, 'documents' => 0, 'days' => $dates->all()],
            'warning' => "أُعيد تأريخ {$count} حركة مخزون للطلبات المنقولة إلى {$toDate}، وأُعيد حساب أيام المخزون من {$first} إلى {$last}. كميات المخزون الحالية لم تتغير.",
        ];
    }

    /**
     * Daily rows of the new day for every pair, closed the way the old day is.
     * An old day that is still open is closed at the cut and the new day stays
     * open; its rows are stamped with the cut so the day close aggregates every
     * movement since then.
     *
     * @param  list<\stdClass>  $days  the old day's rows
     * @param  list<array{0: int, 1: int}>  $pairs
     */
    private function openNextDay(array $days, array $pairs, string $to, string $cutSql, TransferLedger $ledger): void
    {
        $closedAt = [];
        foreach ($days as $day) {
            $closedAt[$day->product_id.':'.$day->warehouse_id] = $day->closed_at;
            if ($day->closed_at === null) {
                $this->rebuilder->remember($day, $ledger);
                DB::table(StockDayRebuilder::TABLE)->where('id', $day->id)->update(['closed_at' => $cutSql, 'updated_at' => now()]);
            }
        }

        $default = $days[0]->closed_at;
        $now = now()->toDateTimeString();
        $zero = array_fill_keys(array_keys(InventoryDailyAggregationService::COLUMN_REASONS), 0);

        $rows = array_map(fn (array $pair): array => [
            'product_id' => $pair[0],
            'warehouse_id' => $pair[1],
            'date' => $to,
            'start_quantity' => 0,
            'end_quantity' => 0,
            'closed_at' => $closedAt[$pair[0].':'.$pair[1]] ?? $default,
            'created_at' => $cutSql,
            'updated_at' => $now,
        ] + $zero, $pairs);

        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table(StockDayRebuilder::TABLE)->insert($chunk);
        }

        foreach (DB::table(StockDayRebuilder::TABLE)->whereDate('date', $to)->pluck('id') as $id) {
            $ledger->rowCreated(StockDayRebuilder::TABLE, (int) $id);
        }
    }

    /**
     * @param  list<\stdClass>  $rows  with id and business_date
     */
    private function redate(string $table, array $rows, string $date, TransferLedger $ledger): void
    {
        foreach ($rows as $row) {
            $ledger->rememberRow($table, (int) $row->id, ['business_date' => $row->business_date]);
        }

        foreach (array_chunk(array_map(fn (\stdClass $row): int => (int) $row->id, $rows), 500) as $chunk) {
            DB::table($table)->whereIn('id', $chunk)->update(['business_date' => $date]);
        }
    }

    /**
     * @param  iterable<\stdClass>  $rows  with product_id and warehouse_id
     * @return list<array{0: int, 1: int}>
     */
    private function pairs(iterable $rows): array
    {
        $pairs = [];
        foreach ($rows as $row) {
            $pairs[$row->product_id.':'.$row->warehouse_id] = [(int) $row->product_id, (int) $row->warehouse_id];
        }

        return array_values($pairs);
    }

    /**
     * @return array{stock: array<string, mixed>, warning: string|null}
     */
    private function none(): array
    {
        return ['stock' => ['status' => 'none'], 'warning' => null];
    }

    /**
     * @return array{stock: array<string, mixed>, warning: string}
     */
    private function skipped(string $warning): array
    {
        return ['stock' => ['status' => 'skipped'], 'warning' => $warning];
    }
}
