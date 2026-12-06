<?php

namespace App\Services\ShiftTransfer;

use App\Services\InventoryDailyAggregationService;
use Illuminate\Support\Facades\DB;

/**
 * Recomputes existing stock days (rows of `inventory_item_movement_daily`) from
 * the movements that carry each day's business date, for chosen
 * (product, warehouse) pairs and an inclusive range of dates.
 *
 * - The quantity columns use the day close's own operation/reason mapping
 *   ({@see InventoryDailyAggregationService::COLUMN_REASONS}).
 * - The first day of the range keeps its opening balance; every later day opens
 *   with the end of the previous existing day of the pair.
 * - A day ends at opening + the net of all its movements (in minus out, every
 *   reason: stocktaking and adjustments count too) + its residual, the amount by
 *   which the day's stored end differed from that sum before the operation (the
 *   day close stores the live quantity). Keeping the residual means a rebuild
 *   that moves nothing changes nothing, and the last day of a range ends where
 *   it ended before.
 *
 * The live quantities in `inventory_items` are never touched. Every changed row
 * is remembered in the ledger first.
 */
final class StockDayRebuilder
{
    public const TABLE = 'inventory_item_movement_daily';

    /**
     * Residual of every existing day in the range, read before any movement
     * changes its date.
     *
     * @param  list<array{0: int, 1: int}>  $pairs  (product_id, warehouse_id)
     * @return array<string, float> "product:warehouse:date" => residual
     */
    public function residuals(array $pairs, string $from, string $to): array
    {
        $totals = $this->movementTotals($pairs, $from, $to);
        $residuals = [];

        foreach ($this->dailyRows($pairs, $from, $to) as $row) {
            $key = $this->key($row->product_id, $row->warehouse_id, $row->date);
            // An open day's stored end is just its opening balance: nothing to preserve.
            $residuals[$key] = $row->closed_at === null
                ? 0.0
                : round((float) $row->end_quantity - (float) $row->start_quantity - ($totals[$key]['net'] ?? 0.0), 3);
        }

        return $residuals;
    }

    /**
     * @param  list<array{0: int, 1: int}>  $pairs
     * @param  array<string, float>  $residuals  from {@see residuals()}; a day without one has none
     */
    public function rebuild(array $pairs, string $from, string $to, array $residuals, TransferLedger $ledger): void
    {
        $totals = $this->movementTotals($pairs, $from, $to);
        $previousEnd = [];

        foreach ($this->dailyRows($pairs, $from, $to) as $row) {
            $pair = $row->product_id.':'.$row->warehouse_id;
            $key = $this->key($row->product_id, $row->warehouse_id, $row->date);
            $day = $totals[$key] ?? null;

            $start = $previousEnd[$pair] ?? round((float) $row->start_quantity, 3);
            $end = round($start + ($day['net'] ?? 0.0) + ($residuals[$key] ?? 0.0), 3);
            $previousEnd[$pair] = $end;

            $new = ['start_quantity' => $start, 'end_quantity' => $end];
            foreach (array_keys(InventoryDailyAggregationService::COLUMN_REASONS) as $column) {
                $new[$column] = round((float) ($day[$column] ?? 0.0), 3);
            }

            $changed = false;
            foreach ($new as $column => $value) {
                if (abs((float) $row->{$column} - $value) > 0.0004) {
                    $changed = true;
                    break;
                }
            }
            if (! $changed) {
                continue;
            }

            $this->remember($row, $ledger);
            DB::table(self::TABLE)->where('id', $row->id)->update($new + ['updated_at' => now()]);
            $ledger->rememberStockDate((string) $row->date);
        }
    }

    /**
     * Keep a daily row as it is now, the first time it is about to change.
     */
    public function remember(\stdClass $row, TransferLedger $ledger): void
    {
        $columns = ['start_quantity', 'end_quantity', 'closed_at', ...array_keys(InventoryDailyAggregationService::COLUMN_REASONS)];

        $ledger->rememberRow(self::TABLE, (int) $row->id, array_intersect_key((array) $row, array_flip($columns)));
    }

    /**
     * @param  list<array{0: int, 1: int}>  $pairs
     * @return list<\stdClass> the days' rows, ordered by pair then date, date normalised to Y-m-d
     */
    private function dailyRows(array $pairs, string $from, string $to): array
    {
        $wanted = $this->wanted($pairs);
        $rows = [];

        foreach (array_chunk($this->productIds($pairs), 500) as $products) {
            $query = DB::table(self::TABLE)
                ->whereIn('product_id', $products)
                ->whereDate('date', '>=', $from)
                ->whereDate('date', '<=', $to);

            foreach ($query->get() as $row) {
                $row->date = substr((string) $row->date, 0, 10);
                if (isset($wanted[$row->product_id.':'.$row->warehouse_id])) {
                    $rows[] = $row;
                }
            }
        }

        usort($rows, fn (\stdClass $a, \stdClass $b): int => [$a->product_id, $a->warehouse_id, $a->date, $a->id] <=> [$b->product_id, $b->warehouse_id, $b->date, $b->id]);

        return $rows;
    }

    /**
     * Per pair and day: the quantity columns as the day close sums them and the
     * signed net of every movement.
     *
     * @param  list<array{0: int, 1: int}>  $pairs
     * @return array<string, array<string, float>> "product:warehouse:date" => column => value (plus "net")
     */
    private function movementTotals(array $pairs, string $from, string $to): array
    {
        $wanted = $this->wanted($pairs);
        $totals = [];

        foreach (array_chunk($this->productIds($pairs), 500) as $products) {
            $rows = DB::table('inventory_item_movements as m')
                ->select([
                    'm.product_id',
                    'm.warehouse_id',
                    'm.business_date',
                    ...InventoryDailyAggregationService::reasonSumSelects(),
                    DB::raw("SUM(CASE WHEN m.operation = 'in' THEN m.quantity ELSE -m.quantity END) as net"),
                ])
                ->whereIn('m.product_id', $products)
                ->whereDate('m.business_date', '>=', $from)
                ->whereDate('m.business_date', '<=', $to)
                ->groupBy('m.product_id', 'm.warehouse_id', 'm.business_date')
                ->get();

            foreach ($rows as $row) {
                if (! isset($wanted[$row->product_id.':'.$row->warehouse_id])) {
                    continue;
                }

                $key = $this->key($row->product_id, $row->warehouse_id, $row->business_date);
                foreach ([...array_keys(InventoryDailyAggregationService::COLUMN_REASONS), 'net'] as $column) {
                    $totals[$key][$column] = ($totals[$key][$column] ?? 0.0) + (float) $row->{$column};
                }
            }
        }

        return $totals;
    }

    private function key(int|string $product, int|string $warehouse, string $date): string
    {
        return $product.':'.$warehouse.':'.substr($date, 0, 10);
    }

    /**
     * @param  list<array{0: int, 1: int}>  $pairs
     * @return array<string, true>
     */
    private function wanted(array $pairs): array
    {
        $wanted = [];
        foreach ($pairs as [$product, $warehouse]) {
            $wanted[$product.':'.$warehouse] = true;
        }

        return $wanted;
    }

    /**
     * @param  list<array{0: int, 1: int}>  $pairs
     * @return list<int>
     */
    private function productIds(array $pairs): array
    {
        return array_values(array_unique(array_map(fn (array $pair): int => (int) $pair[0], $pairs)));
    }
}
