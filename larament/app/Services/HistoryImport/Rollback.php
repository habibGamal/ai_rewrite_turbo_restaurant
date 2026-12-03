<?php

namespace App\Services\HistoryImport;

use App\Models\PaymentMethod;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class Rollback
{
    /**
     * @return array{deleted_shifts: int, deleted_orders: int, deleted_customers: int, deleted_products: int, deleted_category: bool}
     */
    public function rollback(string $run): array
    {
        $logPath = HistoryImportHelper::resolveRunLogPath($run);
        $log = HistoryImportHelper::readRunLog($run);

        if ($log === null) {
            throw new RuntimeException("سجل التشغيل «{$run}» غير موجود.");
        }

        if (! empty($log['rolled_back_at'])) {
            throw new RuntimeException('تم التراجع عن عملية الاستيراد هذه مسبقًا.');
        }

        if (! empty($log['pushed_at'])) {
            throw new RuntimeException('لا يمكن التراجع عن عملية استيراد تم إرسالها إلى المنصة المركزية.');
        }

        /** @var list<int> $shiftIds */
        $shiftIds = array_values(array_map('intval', (array) ($log['shift_ids'] ?? [])));
        /** @var list<int> $orderIds */
        $orderIds = array_values(array_map('intval', (array) ($log['order_ids'] ?? [])));
        /** @var list<int> $reusedShiftOrderIds */
        $reusedShiftOrderIds = array_values(array_map('intval', (array) ($log['reused_shift_order_ids'] ?? [])));
        /** @var list<int> $createdCustomerIds */
        $createdCustomerIds = array_values(array_map('intval', (array) ($log['created_customer_ids'] ?? [])));

        /** @var list<int> $createdProductIds */
        $createdProductIds = array_values(array_map('intval', (array) ($log['created_product_ids'] ?? [])));
        $createdCategoryId = isset($log['created_category_id']) ? (int) $log['created_category_id'] : null;

        if ($shiftIds !== []) {
            foreach (array_chunk($shiftIds, 500) as $chunk) {
                $shiftOrderIds = DB::table('orders')
                    ->whereIn('shift_id', $chunk)
                    ->pluck('id')
                    ->map(fn ($id): int => (int) $id)
                    ->all();

                if (array_diff($shiftOrderIds, $orderIds) !== []) {
                    throw new RuntimeException('لا يمكن التراجع عن هذا التشغيل لأن وردياته تحتوي على طلبات مضافة من تشغيلات لاحقة؛ يُرجى التراجع عن التشغيلات الأحدث أولًا (من الأحدث إلى الأقدم).');
                }
            }
        }

        $deletedShifts = 0;
        $deletedOrders = 0;
        $deletedCustomers = 0;
        $deletedProducts = 0;
        $deletedCategory = false;

        DB::transaction(function () use (
            $shiftIds,
            $reusedShiftOrderIds,
            $createdCustomerIds,
            $createdProductIds,
            $createdCategoryId,
            &$deletedProducts,
            &$deletedCategory,
            &$deletedShifts,
            &$deletedOrders,
            &$deletedCustomers,
        ): void {
            if ($shiftIds !== []) {
                foreach (array_chunk($shiftIds, 500) as $chunk) {
                    $deletedOrders += DB::table('orders')->whereIn('shift_id', $chunk)->count();
                    // FK cascade removes orders -> order_items and payments.
                    $deletedShifts += DB::table('shifts')->whereIn('id', $chunk)->delete();
                }
            }

            if ($reusedShiftOrderIds !== []) {
                $affectedShiftIds = DB::table('orders')
                    ->whereIn('id', $reusedShiftOrderIds)
                    ->distinct()
                    ->pluck('shift_id')
                    ->map(fn ($id): int => (int) $id)
                    ->all();

                foreach (array_chunk($reusedShiftOrderIds, 500) as $chunk) {
                    $deletedOrders += DB::table('orders')->whereIn('id', $chunk)->delete();
                }

                foreach ($affectedShiftIds as $shiftId) {
                    $cashTotal = (float) DB::table('payments')
                        ->where('shift_id', $shiftId)
                        ->where('method', PaymentMethod::CODE_CASH)
                        ->sum('amount');

                    DB::table('shifts')->where('id', $shiftId)->update([
                        'end_cash' => round($cashTotal, 2),
                        'real_cash' => round($cashTotal, 2),
                    ]);
                }
            }

            if ($createdCustomerIds !== []) {
                foreach (array_chunk($createdCustomerIds, 500) as $chunk) {
                    $deletedCustomers += DB::table('customers')
                        ->whereIn('id', $chunk)
                        ->whereNotExists(function ($query): void {
                            $query->select(DB::raw(1))
                                ->from('orders')
                                ->whereColumn('orders.customer_id', 'customers.id');
                        })
                        ->delete();
                }
            }

            // order_items.product_id cascades, so a created product is deleted only when
            // no remaining order line (e.g. from an earlier run) references it.
            foreach (array_chunk($createdProductIds, 500) as $chunk) {
                $unused = DB::table('products')
                    ->whereIn('id', $chunk)
                    ->whereNotExists(function ($query): void {
                        $query->select(DB::raw(1))
                            ->from('order_items')
                            ->whereColumn('order_items.product_id', 'products.id');
                    })
                    ->pluck('id')
                    ->all();

                if ($unused === []) {
                    continue;
                }

                DB::table('inventory_items')->whereIn('product_id', $unused)->delete();
                DB::table('product_barcodes')->whereIn('product_id', $unused)->delete();
                $deletedProducts += DB::table('products')->whereIn('id', $unused)->delete();
            }

            if ($createdCategoryId !== null && $createdCategoryId > 0) {
                $deletedCategory = DB::table('categories')
                    ->where('id', $createdCategoryId)
                    ->whereNotExists(function ($query): void {
                        $query->select(DB::raw(1))
                            ->from('products')
                            ->whereColumn('products.category_id', 'categories.id');
                    })
                    ->delete() > 0;
            }
        });

        $log['rolled_back_at'] = Carbon::now(HistoryImportHelper::TIMEZONE)->toIso8601String();
        file_put_contents($logPath, json_encode($log, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        return [
            'deleted_shifts' => $deletedShifts,
            'deleted_orders' => $deletedOrders,
            'deleted_customers' => $deletedCustomers,
            'deleted_products' => $deletedProducts,
            'deleted_category' => $deletedCategory,
        ];
    }
}
