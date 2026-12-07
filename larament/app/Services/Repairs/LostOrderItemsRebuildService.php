<?php

namespace App\Services\Repairs;

use App\Enums\ProductType;
use App\Models\Category;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Shift;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Rebuilds order lines that were wiped when their product was hard-deleted
 * (order_items.product_id used to cascade on delete).
 *
 * The order header (sub_total, total, profit) survived, and the shift log
 * files in storage/logs/shifts keep every item change with the product id,
 * name and quantity. Replaying those changes gives the final quantity per
 * deleted product; the price and cost come from the gap between the order
 * header and the lines that still exist.
 */
class LostOrderItemsRebuildService
{
    public const CATEGORY_NAME = 'أصناف محذوفة مستعادة';

    private const TOLERANCE = 0.05;

    /**
     * Preview the lines to rebuild.
     *
     * @return array{orders: array<int, array<string, mixed>>, unresolved: array<int, array<string, mixed>>, products: array<int, array<string, mixed>>}
     */
    public function plan(?CarbonInterface $from = null, ?CarbonInterface $to = null, ?string $logsPath = null): array
    {
        $logsPath = rtrim($logsPath ?? storage_path('logs/shifts'), '/');
        $candidates = $this->candidates($from, $to);

        $existingProductIds = Product::query()->pluck('id')->flip();
        $resolved = [];
        $unresolved = [];
        /** @var array<int, array<int, array<string, mixed>>> $pending orders with several lost products, priced in a second pass */
        $pending = [];
        /** @var array<int, array<int, float>> $learnedPrices product id => prices from orders with one lost product */
        $learnedPrices = [];

        foreach ($candidates->groupBy('shift_id') as $shiftId => $orders) {
            $replayed = $this->replayShiftLog((int) $shiftId, $orders->pluck('id')->all(), $logsPath);

            foreach ($orders as $order) {
                $state = $replayed[$order->id] ?? null;
                $base = $this->orderSummary($order);

                if ($state === null) {
                    $unresolved[] = $base + ['reason' => 'لا توجد تعديلات أصناف لهذا الطلب في سجل الوردية'];

                    continue;
                }

                $presentIds = array_flip($order->getAttribute('present_product_ids'));
                $lost = [];
                foreach ($state as $key => $line) {
                    if ($line['quantity'] <= 0 || isset($presentIds[$key])) {
                        continue;
                    }
                    if (! is_int($key)) {
                        $unresolved[] = $base + ['reason' => "الصنف «{$line['name']}» مسجل بلا رقم منتج"];

                        continue 2;
                    }
                    if (isset($existingProductIds[$key])) {
                        // The product still exists, so its line was not wiped by a product delete.
                        continue;
                    }
                    $lost[] = ['product_id' => $key] + $line;
                }

                if ($lost === []) {
                    $unresolved[] = $base + ['reason' => 'السجل لا يحتوي على أصناف محذوفة تفسر الفرق'];

                    continue;
                }

                if (count($lost) === 1 && $lost[0]['unit_price'] === null) {
                    $lost[0]['unit_price'] = round($base['missing_total'] / $lost[0]['quantity'], 2);
                    $learnedPrices[$lost[0]['product_id']][] = $lost[0]['unit_price'];
                }

                $pending[$order->id] = ['order' => $order, 'base' => $base, 'lost' => $lost];
            }
        }

        foreach ($pending as $entry) {
            $result = $this->priceOrder($entry['base'], $entry['lost'], $learnedPrices);
            if (isset($result['reason'])) {
                $unresolved[] = $entry['base'] + ['reason' => $result['reason']];

                continue;
            }
            $resolved[] = $entry['base'] + ['lines' => $result['lines']];
        }

        return [
            'orders' => $resolved,
            'unresolved' => $unresolved,
            'products' => $this->productsToRecreate($resolved),
        ];
    }

    /**
     * Recreate the deleted products (inactive) and insert the rebuilt lines.
     *
     * @param  array{orders: array<int, array<string, mixed>>, products: array<int, array<string, mixed>>}  $plan
     * @return array{products: int, lines: int}
     */
    public function apply(array $plan): array
    {
        return DB::transaction(function () use ($plan): array {
            $createdProducts = 0;
            $createdLines = 0;

            if ($plan['products'] !== []) {
                $category = Category::query()->firstOrCreate(['name' => self::CATEGORY_NAME]);

                foreach ($plan['products'] as $data) {
                    if (Product::query()->whereKey($data['id'])->exists()) {
                        continue;
                    }
                    $product = new Product;
                    $product->forceFill([
                        'id' => $data['id'],
                        'category_id' => $category->id,
                        'name' => $data['name'],
                        'price' => $data['price'],
                        'cost' => $data['cost'],
                        'type' => ProductType::Manufactured,
                        'unit' => 'piece',
                        'is_active' => false,
                    ])->save();
                    $createdProducts++;
                }
            }

            foreach ($plan['orders'] as $order) {
                $orderId = (int) $order['order_id'];
                $locked = Order::query()->whereKey($orderId)->lockForUpdate()->first();
                if ($locked === null) {
                    continue;
                }
                $createdAt = $locked->created_at;

                foreach ($order['lines'] as $line) {
                    $exists = OrderItem::query()
                        ->where('order_id', $orderId)
                        ->where('product_id', $line['product_id'])
                        ->exists();
                    if ($exists) {
                        continue;
                    }

                    $item = new OrderItem([
                        'order_id' => $orderId,
                        'product_id' => $line['product_id'],
                        'quantity' => $line['quantity'],
                        'price' => $line['unit_price'],
                        'cost' => $line['unit_cost'],
                        'total' => $line['total'],
                    ]);
                    $item->created_at = $createdAt;
                    $item->updated_at = $createdAt;
                    $item->save();
                    $createdLines++;
                }
            }

            return ['products' => $createdProducts, 'lines' => $createdLines];
        });
    }

    /**
     * Orders whose stored sub_total is larger than the sum of their remaining lines.
     *
     * @return Collection<int, Order>
     */
    private function candidates(?CarbonInterface $from, ?CarbonInterface $to): Collection
    {
        $lineTotals = DB::table('order_items')
            ->selectRaw('order_id, SUM(total) AS lines_total, SUM(cost * quantity) AS lines_cost')
            ->groupBy('order_id');

        return Order::query()
            ->leftJoinSub($lineTotals, 'lt', 'lt.order_id', '=', 'orders.id')
            ->select('orders.*')
            ->selectRaw('COALESCE(lt.lines_total, 0) AS lines_total, COALESCE(lt.lines_cost, 0) AS lines_cost')
            ->where('orders.status', '!=', 'cancelled')
            ->where('orders.sub_total', '>', 0)
            ->whereRaw('orders.sub_total - COALESCE(lt.lines_total, 0) > '.self::TOLERANCE)
            ->when($from, fn ($q) => $q->where('orders.created_at', '>=', $from->copy()->startOfDay()))
            ->when($to, fn ($q) => $q->where('orders.created_at', '<=', $to->copy()->endOfDay()))
            ->orderBy('orders.id')
            ->get()
            ->each(function (Order $order): void {
                $order->setAttribute('present_product_ids', OrderItem::query()
                    ->where('order_id', $order->id)
                    ->pluck('product_id')
                    ->map(fn ($id) => (int) $id)
                    ->all());
            });
    }

    /**
     * @return array<string, mixed>
     */
    private function orderSummary(Order $order): array
    {
        $missingTotal = round((float) $order->sub_total - (float) $order->getAttribute('lines_total'), 2);
        $missingCost = (float) $order->total
            - (float) $order->tax
            - (float) $order->profit
            - (float) ($order->getAttribute('equipment_cost') ?? 0)
            - (float) $order->getAttribute('lines_cost');

        return [
            'order_id' => $order->id,
            'order_number' => $order->order_number,
            'shift_id' => $order->shift_id,
            'date' => $order->created_at?->toDateString(),
            'sub_total' => (float) $order->sub_total,
            'missing_total' => $missingTotal,
            'missing_cost' => round(max(0.0, $missingCost), 4),
        ];
    }

    /**
     * Replay the item changes of the given orders from the shift log files.
     *
     * @param  array<int, int>  $orderIds
     * @return array<int, array<int|string, array{name: string, quantity: float, unit_price: float|null}>>
     */
    private function replayShiftLog(int $shiftId, array $orderIds, string $logsPath): array
    {
        $wanted = array_flip($orderIds);
        $files = glob("{$logsPath}/shift_{$shiftId}_*.log") ?: [];
        sort($files);

        $state = [];
        foreach ($files as $file) {
            $handle = fopen($file, 'r');
            if ($handle === false) {
                continue;
            }
            while (($line = fgets($handle)) !== false) {
                $context = $this->parseLine($line);
                $orderId = $context['details']['order_id'] ?? null;
                $differences = $context['details']['differences'] ?? null;
                if (! is_numeric($orderId) || ! isset($wanted[(int) $orderId]) || ! is_array($differences)) {
                    continue;
                }
                $orderId = (int) $orderId;
                $state[$orderId] ??= [];

                foreach ($differences as $diff) {
                    $this->applyDifference($state[$orderId], $diff);
                }
            }
            fclose($handle);
        }

        return $state;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function parseLine(string $line): ?array
    {
        if (! str_contains($line, '"differences"')) {
            return null;
        }
        $start = strpos($line, '{');
        if ($start === false) {
            return null;
        }
        $decoded = json_decode(rtrim(substr($line, $start), " \t\n\r\0\x0B[]"), true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @param  array<int|string, array{name: string, quantity: float, unit_price: float|null}>  $state
     * @param  mixed  $diff
     */
    private function applyDifference(array &$state, $diff): void
    {
        if (! is_array($diff) || ! isset($diff['type'])) {
            return;
        }
        $name = (string) ($diff['product_name'] ?? '');
        $key = isset($diff['product_id']) && is_numeric($diff['product_id']) ? (int) $diff['product_id'] : 'name:'.$name;
        $price = isset($diff['unit_price']) && (float) $diff['unit_price'] > 0 ? (float) $diff['unit_price'] : null;

        switch ($diff['type']) {
            case 'added':
                $state[$key] = ['name' => $name, 'quantity' => (float) ($diff['quantity'] ?? 0), 'unit_price' => $price];
                break;
            case 'quantity_changed':
                $state[$key] = [
                    'name' => $name,
                    'quantity' => (float) ($diff['new_quantity'] ?? 0),
                    'unit_price' => $price ?? ($state[$key]['unit_price'] ?? null),
                ];
                break;
            case 'removed':
                unset($state[$key]);
                break;
        }
    }

    /**
     * @param  array<string, mixed>  $base
     * @param  array<int, array<string, mixed>>  $lost
     * @param  array<int, array<int, float>>  $learnedPrices
     * @return array{lines?: array<int, array<string, mixed>>, reason?: string}
     */
    private function priceOrder(array $base, array $lost, array $learnedPrices): array
    {
        $unknown = [];
        foreach ($lost as $i => $line) {
            if ($line['unit_price'] === null && isset($learnedPrices[$line['product_id']])) {
                $lost[$i]['unit_price'] = $this->mostCommon($learnedPrices[$line['product_id']]);
            }
            if ($lost[$i]['unit_price'] === null) {
                $unknown[] = $i;
            }
        }

        $known = array_sum(array_map(fn ($l) => $l['unit_price'] === null ? 0 : $l['unit_price'] * $l['quantity'], $lost));
        if (count($unknown) === 1) {
            $i = $unknown[0];
            $lost[$i]['unit_price'] = round(($base['missing_total'] - $known) / $lost[$i]['quantity'], 2);
        } elseif (count($unknown) > 1) {
            return ['reason' => 'أكثر من صنف محذوف بلا سعر معروف في نفس الطلب'];
        }

        $lines = [];
        $sum = 0.0;
        foreach ($lost as $line) {
            $total = round($line['unit_price'] * $line['quantity'], 2);
            if ($line['unit_price'] <= 0) {
                return ['reason' => 'السعر المحسوب للصنف «'.$line['name'].'» غير صحيح'];
            }
            $sum += $total;
            $lines[] = [
                'product_id' => $line['product_id'],
                'name' => $line['name'],
                'quantity' => $line['quantity'],
                'unit_price' => $line['unit_price'],
                'total' => $total,
            ];
        }

        $gap = round($base['missing_total'] - $sum, 2);
        $allowed = max(self::TOLERANCE, 0.005 * array_sum(array_column($lines, 'quantity')));
        if (abs($gap) > $allowed) {
            return ['reason' => "مجموع الأصناف المستعادة ({$sum}) لا يساوي الفرق ({$base['missing_total']})"];
        }
        // Absorb rounding so the rebuilt lines add up to the stored sub_total exactly.
        $lines[count($lines) - 1]['total'] = round($lines[count($lines) - 1]['total'] + $gap, 2);

        foreach ($lines as $i => $line) {
            $share = $sum > 0 ? $line['total'] / $base['missing_total'] : 0;
            $lines[$i]['unit_cost'] = round($base['missing_cost'] * $share / $line['quantity'], 4);
        }

        return ['lines' => $lines];
    }

    /**
     * @param  array<int, float>  $values
     */
    private function mostCommon(array $values): float
    {
        $counts = array_count_values(array_map(fn ($v) => number_format($v, 2, '.', ''), $values));
        arsort($counts);

        return (float) array_key_first($counts);
    }

    /**
     * Latest name, price and cost seen for each product to recreate.
     *
     * @param  array<int, array<string, mixed>>  $orders
     * @return array<int, array<string, mixed>>
     */
    private function productsToRecreate(array $orders): array
    {
        $products = [];
        foreach ($orders as $order) {
            foreach ($order['lines'] as $line) {
                $id = $line['product_id'];
                $products[$id] = [
                    'id' => $id,
                    'name' => $line['name'],
                    'price' => $line['unit_price'],
                    'cost' => $line['unit_cost'],
                    'orders' => ($products[$id]['orders'] ?? 0) + 1,
                    'quantity' => ($products[$id]['quantity'] ?? 0) + $line['quantity'],
                ];
            }
        }
        ksort($products);

        return array_values($products);
    }
}
